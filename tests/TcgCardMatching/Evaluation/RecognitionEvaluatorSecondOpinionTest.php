<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\Evaluation\CandidateCache;
use App\TcgCardMatching\Evaluation\EvaluationOptions;
use App\TcgCardMatching\Evaluation\Exception\CacheFailedException;
use App\TcgCardMatching\Evaluation\Gd;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\PhotoPreparer;
use App\TcgCardMatching\Evaluation\RecognitionEvaluator;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use App\Tests\Stub\ScriptedCardMatcher;
use App\Tests\Stub\ScriptedReranker;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RecognitionEvaluator::class)]
#[CoversClass(EvaluationOptions::class)]
#[UsesClass(CandidateCache::class)]
#[UsesClass(PhotoPreparer::class)]
#[UsesClass(PhotoOutcome::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(ManifestEntry::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(Gd::class)]
#[UsesClass(\App\TcgCardMatching\Evaluation\ExifOrientation::class)]
#[UsesClass(SecondOpinion::class)]
#[UsesClass(RerankSettings::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(RerankCandidate::class)]
#[UsesClass(MatchPolicy::class)]
#[UsesClass(CacheFailedException::class)]
final class RecognitionEvaluatorSecondOpinionTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/evaluator-opinion-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        // Different photos, because the cache keys on the bytes of the prepared photo
        foreach ([
            'p1' => 320,
            'p2' => 330,
            'p3' => 340,
        ] as $name => $width) {
            file_put_contents($this->directory . '/' . $name . '.jpg', TestImages::jpeg($width, 450));
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAPhotoInTheCacheMakesNoCallAndGivesTheSameOutcome(): void
    {
        $cache = new CandidateCache($this->directory . '/cache');
        $first = new ScriptedCardMatcher([[
            'A' => 0.7,
            'B' => 0.8,
        ]]);
        $before = $this->evaluator($first)->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));
        $second = new ScriptedCardMatcher([[
            'Z' => 0.99,
        ]]);

        $after = $this->evaluator($second)->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));

        self::assertCount(1, $first->queries());
        self::assertSame([], $second->queries(), 'no matcher call for a photo that is cached');
        self::assertEquals($before, $after);
        self::assertSame(['B', 'A'], array_map(static fn (ScoredCard $c): string => $c->findId, At::of($after, 0)->candidates));
    }

    public function testOnlyPhotosThatAreNotCachedAreAsked(): void
    {
        $cache = new CandidateCache($this->directory . '/cache');
        $this->evaluator(new ScriptedCardMatcher([[
            'A' => 0.9,
        ]]))->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));
        $matcher = new ScriptedCardMatcher([[
            'B' => 0.9,
        ], [
            'C' => 0.9,
        ]]);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1', 'p2', 'p3'), new EvaluationOptions($cache));

        self::assertCount(2, $matcher->queries());
        self::assertSame(['A', 'B', 'C'], array_map(static fn (PhotoOutcome $o): string => At::of($o->candidates, 0)->findId, $outcomes));
    }

    public function testWithoutACacheEveryPhotoIsAsked(): void
    {
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.9,
        ], [
            'A' => 0.9,
        ]]);
        $evaluator = $this->evaluator($matcher);

        $evaluator->evaluate($this->directory, $this->entries('p1'));
        $evaluator->evaluate($this->directory, $this->entries('p1'));

        self::assertCount(2, $matcher->queries());
    }

    public function testAnEmptyAnswerOrAnErrorIsNotCached(): void
    {
        $cache = new CandidateCache($this->directory . '/cache');
        $matcher = new ScriptedCardMatcher([[], [
            'A' => 0.9,
        ]]);
        $evaluator = $this->evaluator($matcher);

        $evaluator->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));
        $evaluator->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));

        self::assertCount(2, $matcher->queries(), 'the empty answer (an index that is not ready) is asked again');
    }

    public function testACacheThatCannotBeWrittenDoesNotLoseTheAnswer(): void
    {
        file_put_contents($this->directory . '/blocked', 'a file');
        $cache = new CandidateCache($this->directory . '/blocked/cache');

        $outcomes = $this->evaluator(new ScriptedCardMatcher([[
            'A' => 0.9,
        ]]))->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions($cache));

        self::assertFalse(At::of($outcomes, 0)->failed());
        self::assertSame('A', At::of(At::of($outcomes, 0)->candidates, 0)->findId);
    }

    public function testPaidCallsAreThePhotosThatAreNotInTheCache(): void
    {
        $cache = new CandidateCache($this->directory . '/cache');
        $evaluator = $this->evaluator(new ScriptedCardMatcher([[
            'A' => 0.9,
        ], [
            'A' => 0.9,
        ]]));
        $evaluator->evaluate($this->directory, $this->entries('p1', 'p2'), new EvaluationOptions($cache));

        self::assertSame(1, $evaluator->paidCalls($this->directory, $this->entries('p1', 'p2', 'p3'), $cache));
        self::assertSame(3, $evaluator->paidCalls($this->directory, $this->entries('p1', 'p2', 'p3'), null));
        self::assertSame(0, $evaluator->paidCalls($this->directory, $this->entries('p1', 'p2'), $cache));
    }

    public function testTwoCopiesOfAPhotoCostOneCall(): void
    {
        copy($this->directory . '/p1.jpg', $this->directory . '/copy.jpg');
        $cache = new CandidateCache($this->directory . '/cache');
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.9,
        ]]);
        $evaluator = $this->evaluator($matcher);

        self::assertSame(1, $evaluator->paidCalls($this->directory, $this->entries('p1', 'copy'), $cache));
        $outcomes = $evaluator->evaluate($this->directory, $this->entries('p1', 'copy'), new EvaluationOptions($cache));

        self::assertCount(1, $matcher->queries());
        self::assertCount(2, $outcomes);
        self::assertEquals(At::of($outcomes, 0)->candidates, At::of($outcomes, 1)->candidates);
    }

    public function testAPhotoThatCannotBePreparedMakesNoCall(): void
    {
        file_put_contents($this->directory . '/broken.jpg', 'not an image');

        self::assertSame(1, $this->evaluator(new ScriptedCardMatcher([]))->paidCalls($this->directory, $this->entries('broken', 'p1'), new CandidateCache($this->directory . '/cache')));
    }

    public function testASecondOpinionIsAskedOnlyForPhotosThatAreNotClearAndItsVerdictIsKept(): void
    {
        $reranker = new ScriptedReranker(['B R'], 'ocr');
        $matcher = new ScriptedCardMatcher([
            [
                'A R' => 0.97,
                'B R' => 0.90,
            ],
            [
                'A R' => 0.97,
                'B R' => 0.96,
                'C R' => 0.90,
            ],
            [
                'A R' => 0.80,
            ],
        ]);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1', 'p2', 'p3'), new EvaluationOptions(secondOpinion: new SecondOpinion($reranker, new RerankSettings('ocr'))));

        self::assertNull(At::of($outcomes, 0)->secondOpinion, 'clear: not asked');
        self::assertSame('B R', At::of($outcomes, 1)->pickedFindId());
        self::assertSame('ocr', At::of($outcomes, 1)->secondOpinion?->source);
        self::assertNull(At::of($outcomes, 2)->secondOpinion, 'nothing above the minimum score: not asked');
        self::assertCount(1, $reranker->asked());
        self::assertSame(['A R', 'B R', 'C R'], array_map(static fn (RerankCandidate $c): string => $c->findId, At::of($reranker->asked(), 0)));
    }

    public function testTheSecondOpinionSeesTheCandidatesTheWebWouldShowWithNamesFromTheDatabase(): void
    {
        $reranker = new ScriptedReranker();
        $matcher = new ScriptedCardMatcher([[
            'SAMPLE/001 SR' => 0.97,
            'SAMPLE/002 R' => 0.96,
            'SAMPLE/003 R' => 0.95,
            'SAMPLE/004 R' => 0.94,
            'SAMPLE/005 R' => 0.93,
            'SAMPLE/006 R' => 0.92,
            'SAMPLE/007 R' => 0.80,
        ]]);
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturn([
            new TcgCard()->setName('Sample Card A')->setCardNumber(new CardNumber('SAMPLE/001'))->setRarity(new Rarity('SR'))->setImage('https://example.com/a.jpg'),
            new TcgCard()->setName('Sample Card B')->setCardNumber(new CardNumber('SAMPLE/002'))->setRarity(new Rarity('R')),
        ]);

        new RecognitionEvaluator($matcher, new PhotoPreparer(), new MatchPolicy(maxCandidates: 5), $repository)
            ->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions(secondOpinion: new SecondOpinion($reranker, new RerankSettings('ocr'))));

        $asked = At::of($reranker->asked(), 0);
        self::assertEquals([new RerankCandidate('SAMPLE/001 SR', 'Sample Card A', 'https://example.com/a.jpg', 0.97), new RerankCandidate('SAMPLE/002 R', 'Sample Card B', null, 0.96)], $asked, 'at most five shown, cards without a row are left out');
    }

    public function testNoSecondOpinionMeansNoVerdictAndNoDatabaseAccess(): void
    {
        $repository = $this->createMock(TcgCardRepositoryInterface::class);
        $repository->expects(self::never())->method('findBy');
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.97,
            'B' => 0.96,
        ]]);

        $outcomes = new RecognitionEvaluator($matcher, new PhotoPreparer(), new MatchPolicy(), $repository)->evaluate($this->directory, $this->entries('p1'));

        self::assertNull(At::of($outcomes, 0)->secondOpinion);
    }

    public function testAClearPhotoDoesNotTouchTheDatabaseEither(): void
    {
        $repository = $this->createMock(TcgCardRepositoryInterface::class);
        $repository->expects(self::never())->method('findBy');
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.97,
            'B' => 0.80,
        ]]);

        new RecognitionEvaluator($matcher, new PhotoPreparer(), new MatchPolicy(), $repository)
            ->evaluate($this->directory, $this->entries('p1'), new EvaluationOptions(secondOpinion: new SecondOpinion(new ScriptedReranker(['A']), new RerankSettings('ocr'))));
    }

    public function testTheOutcomeHookIsCalledAfterEveryPhoto(): void
    {
        $seen = [];
        $options = new EvaluationOptions(onOutcome: static function (PhotoOutcome $outcome) use (&$seen): void {
            $seen[] = $outcome->file;
        });

        $this->evaluator(new ScriptedCardMatcher([[
            'A' => 0.9,
        ], [
            'A' => 0.9,
        ]]))->evaluate($this->directory, $this->entries('p1', 'p2'), $options);

        self::assertSame(['p1.jpg', 'p2.jpg'], $seen);
    }

    /**
     * @return list<ManifestEntry>
     */
    private function entries(string ...$names): array
    {
        return array_values(array_map(static fn (string $name): ManifestEntry => new ManifestEntry($name . '.jpg', 'A', 2), $names));
    }

    private function evaluator(ScriptedCardMatcher $matcher): RecognitionEvaluator
    {
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturnCallback(static function (array $criteria): array {
            $cards = [];
            $findIds = $criteria['findId'] ?? [];
            \assert(\is_array($findIds));
            foreach ($findIds as $findId) {
                \assert(\is_string($findId));
                $parts = explode(' ', $findId, 2);
                $cards[] = new TcgCard()->setName('Sample Card ' . $findId)->setCardNumber(new CardNumber($parts[0]))->setRarity(new Rarity($parts[1] ?? 'R'));
            }

            return $cards;
        });

        return new RecognitionEvaluator($matcher, new PhotoPreparer(), new MatchPolicy(), $repository);
    }
}
