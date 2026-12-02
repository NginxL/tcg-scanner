<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Console;

use App\TcgCardMatching\Console\MatchSettingsCommand;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\RerankSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(MatchSettingsCommand::class)]
#[UsesClass(MatchPolicy::class)]
final class MatchSettingsCommandTest extends TestCase
{
    public function testShowsTheEffectiveSettings(): void
    {
        $tester = $this->tester(new MatchPolicy(minScore: 0.8, maxCandidates: 7, autoSaveScore: 0.95, autoSaveMargin: 0.05));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $output = $tester->getDisplay();
        self::assertStringContainsString('MATCH_MIN_SCORE', $output);
        self::assertStringContainsString('0.8', $output);
        self::assertMatchesRegularExpression('/MATCH_MAX_CANDIDATES[^\n]*7/', $output);
        self::assertMatchesRegularExpression('/MATCH_AUTO_SAVE_SCORE[^\n]*0\.95/', $output);
        self::assertMatchesRegularExpression('/MATCH_AUTO_SAVE_MARGIN[^\n]*0\.05/', $output);
        self::assertMatchesRegularExpression('/numCandidates[^\n]*140/', $output);
    }

    public function testShowsTheSecondOpinionSettings(): void
    {
        $tester = $this->tester(new MatchPolicy(), new RerankSettings('ocr,llm', false, 2.5));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $output = $tester->getDisplay();
        self::assertMatchesRegularExpression('/MATCH_RERANKER[^\n]*ocr,llm/', $output);
        self::assertMatchesRegularExpression('/MATCH_RERANK_AUTO_SAVE[^\n]*no/', $output);
        self::assertMatchesRegularExpression('/MATCH_OCR_TIMEOUT[^\n]*2\.5/', $output);
        self::assertMatchesRegularExpression('/second opinions ready to ask[^\n]*0/', $output);
    }

    public function testShowsNoneWhenNoSecondOpinionIsConfigured(): void
    {
        $tester = $this->tester(new MatchPolicy());

        $tester->execute([]);

        self::assertMatchesRegularExpression('/MATCH_RERANKER[^\n]*none/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/MATCH_RERANK_AUTO_SAVE[^\n]*yes/', $tester->getDisplay());
    }

    private function tester(MatchPolicy $policy, RerankSettings $settings = new RerankSettings()): CommandTester
    {
        $application = new Application();
        $application->addCommand(new MatchSettingsCommand($policy, $settings, new ChainReranker([], new NullLogger())));

        return new CommandTester($application->find('app:match:settings'));
    }
}
