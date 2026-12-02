<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\LlmAnswerParser;
use App\TcgCardMatching\Rerank\Llm\LlmAsker;
use App\TcgCardMatching\Rerank\Llm\LlmConfiguration;
use App\TcgCardMatching\Rerank\Llm\LlmCooldown;
use App\TcgCardMatching\Rerank\Llm\LlmDailyBudget;
use App\TcgCardMatching\Rerank\Llm\LlmImageUrlSupport;
use App\TcgCardMatching\Rerank\Llm\LlmPromptBuilder;
use App\TcgCardMatching\Rerank\Llm\LlmReranker;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\Tests\Stub\ScriptedLlmPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(LlmReranker::class)]
#[CoversClass(LlmAsker::class)]
final class LlmRerankerTest extends TestCase
{
    private const string OPENROUTER_KEY = 'or-key-should-never-be-logged';

    private const string GEMINI_KEY = 'gm-key-should-never-be-logged';

    private const string MODELS = 'openrouter:vendor/model-a:free,openrouter:vendor/model-b:free,gemini:flash-x';

    private const string PICK_B = '{"findId": "card-b", "reason": "same artwork"}';

    private ScriptedLlmPlatform $platform;

    private BufferingLogger $logger;

    private MockClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        $this->platform = new ScriptedLlmPlatform([]);
        $this->logger = new BufferingLogger();
        $this->clock = new MockClock('2026-12-02 10:00:00');
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The buffering logger prints what is left when it is destroyed; the tests have read what they need.
        $this->logger->cleanLogs();
    }

    public function testTheFirstModelsAnswerIsTheVerdict(): void
    {
        $verdict = $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ])->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $verdict->pickedFindId);
        self::assertSame('llm:openrouter:vendor/model-a:free', $verdict->source);
        self::assertSame('same artwork', $verdict->detail);
        self::assertSame(['vendor/model-a:free'], $this->platform->asked());
    }

    public function testNullFromAModelIsAnAnswerAndNoOtherModelIsAsked(): void
    {
        $verdict = $this->reranker([
            'vendor/model-a:free' => '{"findId": null, "reason": "unsure"}',
        ])
            ->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('unsure', $verdict->detail);
        self::assertSame(['vendor/model-a:free'], $this->platform->asked());
    }

    public function testARateLimitedModelIsSkippedForTheCooldownAndTheNextIsAsked(): void
    {
        $script = [
            'vendor/model-a:free' => new RateLimitExceededException(30, 'quota used'),
            'vendor/model-b:free' => self::PICK_B,
        ];
        $reranker = $this->reranker($script);

        $first = $reranker->rerank('jpeg-bytes', $this->candidates());
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $first->pickedFindId);
        self::assertSame('card-b', $second->pickedFindId);
        self::assertSame(['vendor/model-a:free', 'vendor/model-b:free', 'vendor/model-b:free'], $this->platform->asked());
    }

    public function testAServerErrorOrAnUnusableAnswerMovesOnWithoutACooldown(): void
    {
        $script = [
            'vendor/model-a:free' => new ServerException(503, 'down'),
            'vendor/model-b:free' => 'I cannot tell.',
            'flash-x' => self::PICK_B,
        ];
        $reranker = $this->reranker($script);

        $first = $reranker->rerank('jpeg-bytes', $this->candidates());
        $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('llm:gemini:flash-x', $first->source);
        self::assertCount(6, $this->platform->asked(), 'no cool-down: every photo asks every model again');
    }

    public function testATimeoutMovesOnToTheNextModel(): void
    {
        $script = [
            'vendor/model-a:free' => new TimeoutException('Idle timeout reached'),
            'vendor/model-b:free' => self::PICK_B,
        ];

        $verdict = $this->reranker($script)->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $verdict->pickedFindId);
    }

    public function testWhenEveryModelFailsTheVerdictIsUndecidedAndNothingIsThrown(): void
    {
        $script = [
            'vendor/model-a:free' => new RateLimitExceededException(),
            'vendor/model-b:free' => new TimeoutException('Idle timeout reached'),
            'flash-x' => '{"findId": "card-z"}',
        ];

        $verdict = $this->reranker($script)->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('llm', $verdict->source);
        self::assertSame('no model gave a usable answer', $verdict->detail);
        self::assertCount(3, $this->platform->asked());
    }

    public function testWhenEveryModelIsCoolingDownNothingIsAsked(): void
    {
        $script = [
            'vendor/model-a:free' => new RateLimitExceededException(),
            'vendor/model-b:free' => new RateLimitExceededException(),
            'flash-x' => new RateLimitExceededException(),
        ];
        $reranker = $this->reranker($script);
        $reranker->rerank('jpeg-bytes', $this->candidates());
        $askedBefore = \count($this->platform->asked());

        $verdict = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertCount($askedBefore, $this->platform->asked());
    }

    public function testNoFurtherModelIsAskedOnceTheTimeIsUp(): void
    {
        $script = [
            'vendor/model-a:free' => new TimeoutException('Idle timeout reached'),
            'vendor/model-b:free' => self::PICK_B,
        ];

        $verdict = $this->reranker($script, timeout: 0.0)->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame(['vendor/model-a:free'], $this->platform->asked());
    }

    public function testWithoutKeysTheRerankerIsOffAndAsksNobody(): void
    {
        $verdict = $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ], openRouterKey: '', geminiKey: '')
            ->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame([], $this->platform->asked());
        self::assertStringContainsString('no model', $verdict->detail);
    }

    public function testAnEmptyModelListIsOff(): void
    {
        $verdict = $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ], models: '')->rerank('jpeg-bytes', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame([], $this->platform->asked());
    }

    public function testNoCandidatesNeedNoQuestion(): void
    {
        $verdict = $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ])->rerank('jpeg-bytes', []);

        self::assertNull($verdict->pickedFindId);
        self::assertSame([], $this->platform->asked());
    }

    public function testTheDailyLimitStopsTheQuestions(): void
    {
        $reranker = $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ], dailyLimit: 2);

        $reranker->rerank('jpeg-bytes', $this->candidates());
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());
        $third = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $second->pickedFindId);
        self::assertNull($third->pickedFindId);
        self::assertSame('daily limit reached', $third->detail);
        self::assertCount(2, $this->platform->asked());
    }

    public function testAModelThatRefusesImageUrlsIsAskedAgainWithoutThemAndRemembered(): void
    {
        $refusal = new RuntimeException('Error "404"-- (-): "No endpoints found that support image URLs".');
        $reranker = $this->reranker([
            'vendor/model-a:free' => [$refusal, self::PICK_B, self::PICK_B],
        ], dailyLimit: 10);

        $first = $reranker->rerank('jpeg-bytes', $this->candidates());
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $first->pickedFindId);
        self::assertSame('llm:openrouter:vendor/model-a:free', $first->source);
        self::assertSame('card-b', $second->pickedFindId);
        self::assertSame(['vendor/model-a:free', 'vendor/model-a:free', 'vendor/model-a:free'], $this->platform->asked());
        $inputs = array_map(serialize(...), $this->platform->inputs());
        self::assertStringContainsString('images.example.com', ($inputs[0] ?? ''));
        self::assertStringNotContainsString('images.example.com', ($inputs[1] ?? ''), 'the second request has no picture URLs');
        self::assertStringContainsString('Sample Card A', ($inputs[1] ?? ''));
        self::assertStringNotContainsString('images.example.com', ($inputs[2] ?? ''), 'the next photo goes straight without them');
    }

    public function testTheRetryWithoutImageUrlsCountsAsOnePhotoForTheDailyLimit(): void
    {
        $refusal = new RuntimeException('Error "404"-- (-): "No endpoints found that support image URLs".');
        $reranker = $this->reranker([
            'vendor/model-a:free' => [$refusal, self::PICK_B, self::PICK_B],
        ], dailyLimit: 2);

        $reranker->rerank('jpeg-bytes', $this->candidates());
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());
        $third = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('card-b', $second->pickedFindId);
        self::assertSame('daily limit reached', $third->detail);
    }

    public function testAnotherErrorIsNotRetriedWithoutImageUrls(): void
    {
        $reranker = $this->reranker([
            'vendor/model-a:free' => new RuntimeException('Error "404"-- (-): "No such model".'),
            'vendor/model-b:free' => self::PICK_B,
        ]);

        $verdict = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('llm:openrouter:vendor/model-b:free', $verdict->source);
        self::assertSame(['vendor/model-a:free', 'vendor/model-b:free'], $this->platform->asked());
    }

    public function testTheDailyFreeQuotaCoolsEveryFreeModelDownUntilMidnightUtc(): void
    {
        $quota = new RateLimitExceededException(null, 'Rate limit exceeded: free-models-per-day-high-balance');
        $reranker = $this->reranker([
            'vendor/model-a:free' => [$quota, self::PICK_B],
            'vendor/model-b:free' => self::PICK_B,
            'flash-x' => self::PICK_B,
        ]);

        $first = $reranker->rerank('jpeg-bytes', $this->candidates());
        $this->clock->sleep(3600 * 13);
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());
        $this->clock->sleep(3601);
        $third = $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('llm:openrouter:vendor/model-b:free', $first->source);
        self::assertSame('llm:gemini:flash-x', $second->source, 'model-b shares the quota: 23:00 UTC is still cooling');
        self::assertSame('llm:openrouter:vendor/model-a:free', $third->source, 'after 00:00 UTC the models are asked again');
    }

    public function testAnotherRateLimitOnlyCoolsOneModelDownForTheCooldown(): void
    {
        $reranker = $this->reranker([
            'vendor/model-a:free' => new RateLimitExceededException(30, 'Provider returned error'),
            'vendor/model-b:free' => self::PICK_B,
        ]);

        $reranker->rerank('jpeg-bytes', $this->candidates());
        $second = $reranker->rerank('jpeg-bytes', $this->candidates());
        $this->clock->sleep(601);
        $reranker->rerank('jpeg-bytes', $this->candidates());

        self::assertSame('llm:openrouter:vendor/model-b:free', $second->source);
        self::assertSame(
            ['vendor/model-a:free', 'vendor/model-b:free', 'vendor/model-b:free', 'vendor/model-a:free', 'vendor/model-b:free'],
            $this->platform->asked(),
        );
    }

    public function testTheRequestCarriesThePhotoAndTheCandidates(): void
    {
        $this->reranker([
            'vendor/model-a:free' => self::PICK_B,
        ])->rerank('jpeg-bytes', $this->candidates());

        $request = serialize($this->platform->inputs());
        self::assertStringContainsString('jpeg-bytes', $request);
        self::assertStringContainsString('Sample Card A', $request);
        self::assertStringContainsString('Sample Card B', $request);
        self::assertStringContainsString('card-b', $request);
    }

    public function testNeitherKeysNorThePhotoReachTheLog(): void
    {
        $script = [
            'vendor/model-a:free' => new RateLimitExceededException(null, 'bad key ' . self::OPENROUTER_KEY),
            'vendor/model-b:free' => new ServerException(500, 'echo ' . self::GEMINI_KEY),
            'flash-x' => 'garbage',
        ];

        $this->reranker($script)->rerank('secret-photo-bytes', $this->candidates());

        $log = json_encode($this->logger->cleanLogs(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('vendor/model-a:free', $log);
        self::assertStringNotContainsString(self::OPENROUTER_KEY, $log);
        self::assertStringNotContainsString(self::GEMINI_KEY, $log);
        self::assertStringNotContainsString('secret-photo-bytes', $log);
        self::assertStringNotContainsString(base64_encode('secret-photo-bytes'), $log);
    }

    /**
     * @param array<string, \Throwable|string|list<\Throwable|string>> $script the answer of each model by name
     */
    private function reranker(
        array $script,
        string $models = self::MODELS,
        string $openRouterKey = self::OPENROUTER_KEY,
        string $geminiKey = self::GEMINI_KEY,
        float $timeout = 8.0,
        int $dailyLimit = 0,
    ): LlmReranker {
        $logger = $this->logger = new BufferingLogger();
        $platform = $this->platform = new ScriptedLlmPlatform($script);

        return new LlmReranker(
            new LlmConfiguration($models, $openRouterKey, $geminiKey, $timeout, $logger),
            new LlmCooldown(new ArrayAdapter(0, false, 0, 0, $this->clock), 600, $this->clock),
            new LlmAsker(
                new ServiceLocator([
                    'openrouter' => static fn (): \App\Tests\Stub\ScriptedLlmPlatform => $platform,
                    'gemini' => static fn (): \App\Tests\Stub\ScriptedLlmPlatform => $platform,
                ]),
                new LlmPromptBuilder(),
                new LlmAnswerParser(),
                new LlmImageUrlSupport(new ArrayAdapter()),
            ),
            new LlmDailyBudget(
                new RateLimiterFactory([
                    'id' => 'llm_daily',
                    'policy' => 'fixed_window',
                    'limit' => max(1, $dailyLimit),
                    'interval' => '1 day',
                ], new InMemoryStorage()),
                $dailyLimit,
            ),
            $logger,
        );
    }

    /**
     * @return list<RerankCandidate>
     */
    private function candidates(): array
    {
        return [
            new RerankCandidate('card-a', 'Sample Card A', 'https://images.example.com/a.png', 0.95),
            new RerankCandidate('card-b', 'Sample Card B', 'https://images.example.com/b.png', 0.93),
        ];
    }
}
