<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Console;

use App\TcgCardMatching\Console\MatchSettingsCommand;
use App\TcgCardMatching\MatchPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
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

    private function tester(MatchPolicy $policy): CommandTester
    {
        $application = new Application();
        $application->addCommand(new MatchSettingsCommand($policy));

        return new CommandTester($application->find('app:match:settings'));
    }
}
