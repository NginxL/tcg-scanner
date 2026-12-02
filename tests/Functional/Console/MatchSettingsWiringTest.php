<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\TcgCardMatching\Console\MatchSettingsCommand;
use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\Llm\LlmReranker;
use App\TcgCardMatching\Rerank\Ocr\OcrCardNumberReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The second opinion as the container builds it from MATCH_RERANKER: the settings the container entrypoint checks at
 * start (bin/console app:match:settings) and the chain the use case asks.
 */
#[CoversClass(MatchSettingsCommand::class)]
final class MatchSettingsWiringTest extends KernelTestCase
{
    private string $original = 'none';

    #[\Override]
    protected function setUp(): void
    {
        $this->original = \is_string($_SERVER['MATCH_RERANKER'] ?? null) ? $_SERVER['MATCH_RERANKER'] : 'none';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->set($this->original);
        parent::tearDown();
    }

    public function testNoneTurnsTheSecondOpinionOff(): void
    {
        $this->set('none');

        self::bootKernel();

        $chain = self::getContainer()->get(CandidateRerankerInterface::class);
        self::assertInstanceOf(ChainReranker::class, $chain);
        self::assertCount(0, $chain);
    }

    public function testOcrBuildsTheCardNumberReader(): void
    {
        $this->set('ocr');

        self::bootKernel();

        self::assertCount(1, self::getContainer()->get(ChainReranker::class));
        self::assertInstanceOf(OcrCardNumberReranker::class, self::getContainer()->get(OcrCardNumberReranker::class));
        self::assertSame(Command::SUCCESS, $this->settings()->execute([]));
    }

    public function testLlmBuildsTheVisionModelReranker(): void
    {
        $this->set('llm');

        self::bootKernel();

        self::assertCount(1, self::getContainer()->get(ChainReranker::class));
        self::assertInstanceOf(LlmReranker::class, self::getContainer()->get('app.reranker.llm'));
        self::assertSame(Command::SUCCESS, $this->settings()->execute([]));
    }

    public function testOcrAndLlmAreAskedInThatOrder(): void
    {
        $this->set('ocr,llm');

        self::bootKernel();

        self::assertCount(2, self::getContainer()->get(ChainReranker::class));
        self::assertSame(Command::SUCCESS, $this->settings()->execute([]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badSettings(): iterable
    {
        yield 'an unknown name' => ['vision', 'MATCH_RERANKER is "vision"'];
    }

    #[DataProvider('badSettings')]
    public function testAWrongSettingStopsTheCheckWithAMessageThatNamesTheVariable(string $value, string $message): void
    {
        $this->set($value);
        self::bootKernel();

        try {
            $this->settings()->execute([]);
            self::fail('the settings check must fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function settings(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel ?? self::fail('no kernel'))->find('app:match:settings'));
    }

    private function set(string $value): void
    {
        self::ensureKernelShutdown();
        $_SERVER['MATCH_RERANKER'] = $_ENV['MATCH_RERANKER'] = $value;
        putenv('MATCH_RERANKER=' . $value);
    }
}
