<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\MatchPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MatchPolicy::class)]
#[UsesClass(InvalidMatchSettingsException::class)]
final class MatchPolicyTest extends TestCase
{
    public function testTheDefaultsKeepToday085AndFiveCandidates(): void
    {
        $policy = new MatchPolicy();

        self::assertSame(0.85, $policy->minScore);
        self::assertSame(5, $policy->maxCandidates);
        self::assertSame(0.90, $policy->autoSaveScore);
        self::assertSame(0.025, $policy->autoSaveMargin);
    }

    /**
     * @return iterable<string, array{array<string, float|int>, string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'minimum score below 0' => [[
            'minScore' => -0.01,
        ], 'MATCH_MIN_SCORE is -0.01, but must be a number from 0 to 1'];
        yield 'minimum score above 1' => [[
            'minScore' => 1.01,
        ], 'MATCH_MIN_SCORE is 1.01'];
        yield 'minimum score not a number' => [[
            'minScore' => \NAN,
        ], 'MATCH_MIN_SCORE'];
        yield 'auto-save score above 1' => [[
            'autoSaveScore' => 1.5,
        ], 'MATCH_AUTO_SAVE_SCORE is 1.5'];
        yield 'auto-save score below 0' => [[
            'autoSaveScore' => -1.0,
        ], 'MATCH_AUTO_SAVE_SCORE is -1'];
        yield 'margin above 1' => [[
            'autoSaveMargin' => 2.0,
        ], 'MATCH_AUTO_SAVE_MARGIN is 2'];
        yield 'margin below 0' => [[
            'autoSaveMargin' => -0.1,
        ], 'MATCH_AUTO_SAVE_MARGIN is -0.1'];
        yield 'no candidates' => [[
            'maxCandidates' => 0,
        ], 'MATCH_MAX_CANDIDATES is 0, but must be a whole number from 1 to 20'];
        yield 'negative candidates' => [[
            'maxCandidates' => -3,
        ], 'MATCH_MAX_CANDIDATES is -3'];
        yield 'more than 20 candidates' => [[
            'maxCandidates' => 21,
        ], 'MATCH_MAX_CANDIDATES is 21'];
    }

    /**
     * @param array<string, float|int> $arguments
     */
    #[DataProvider('invalidSettings')]
    public function testARangeViolationNamesTheVariable(array $arguments, string $message): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage($message);

        new MatchPolicy(...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, float|int>}>
     */
    public static function validBoundaries(): iterable
    {
        yield 'everything at its lowest' => [[
            'minScore' => 0.0,
            'maxCandidates' => 1,
            'autoSaveScore' => 0.0,
            'autoSaveMargin' => 0.0,
        ]];
        yield 'everything at its highest' => [[
            'minScore' => 1.0,
            'maxCandidates' => 20,
            'autoSaveScore' => 1.0,
            'autoSaveMargin' => 1.0,
        ]];
    }

    /**
     * @param array<string, float|int> $arguments
     */
    #[DataProvider('validBoundaries')]
    public function testTheLimitsThemselvesAreAccepted(array $arguments): void
    {
        $this->expectNotToPerformAssertions();

        new MatchPolicy(...$arguments);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function candidateCounts(): iterable
    {
        yield 'one' => [1, 20];
        yield 'default' => [5, 100];
        yield 'ten' => [10, 200];
        yield 'twenty' => [20, 400];
    }

    #[DataProvider('candidateCounts')]
    public function testTheVectorSearchConsidersTwentyTimesAsManyCandidates(int $maxCandidates, int $numCandidates): void
    {
        $policy = new MatchPolicy(maxCandidates: $maxCandidates);

        self::assertSame($numCandidates, $policy->numCandidates());
        self::assertGreaterThanOrEqual($policy->maxCandidates, $policy->numCandidates());
    }

    public function testOnlyScoresStrictlyAboveTheMinimumAreShown(): void
    {
        $policy = new MatchPolicy(minScore: 0.85);

        self::assertFalse($policy->isShown(0.84));
        self::assertFalse($policy->isShown(0.85));
        self::assertTrue($policy->isShown(0.8500001));
        self::assertTrue($policy->isShown(1.0));
    }

    /**
     * @return iterable<string, array{float, float|null, bool}>
     */
    public static function autoSaveCases(): iterable
    {
        // MATCH_AUTO_SAVE_SCORE 0.90, MATCH_AUTO_SAVE_MARGIN 0.025
        yield 'a clear single match' => [0.95, null, true];
        yield 'a single match exactly at the score limit' => [0.90, null, true];
        yield 'a single match just below the score limit' => [0.8999, null, false];
        yield 'a weak single match' => [0.86, null, false];
        yield 'a clear winner over a weak runner-up' => [0.96, 0.86, true];
        yield 'margin exactly at the limit' => [0.95, 0.925, true];
        yield 'margin just below the limit' => [0.95, 0.9251, false];
        yield 'margin between the old and the new limit' => [0.95, 0.923, true];
        yield 'margin far below the limit' => [0.95, 0.94, false];
        yield 'both limits exactly met' => [0.90, 0.875, true];
        yield 'score at the limit but a close runner-up' => [0.90, 0.89, false];
        yield 'a wide margin cannot make up for the score' => [0.89, 0.50, false];
        yield 'two equal candidates' => [0.99, 0.99, false];
    }

    #[DataProvider('autoSaveCases')]
    public function testTheBestCandidateIsSavedOnlyWhenScoreAndMarginAreEnough(float $top, ?float $runnerUp, bool $expected): void
    {
        $policy = new MatchPolicy(autoSaveScore: 0.90, autoSaveMargin: 0.025);

        self::assertSame($expected, $policy->shouldAutoSave($top, $runnerUp));
    }

    public function testAMarginOfZeroNeedsOnlyTheScore(): void
    {
        $policy = new MatchPolicy(autoSaveScore: 0.90, autoSaveMargin: 0.0);

        self::assertTrue($policy->shouldAutoSave(0.90, 0.90));
        self::assertFalse($policy->shouldAutoSave(0.89, 0.10));
    }

    public function testAMarginOfOneNeverSavesTwoCandidatesButStillASingleOne(): void
    {
        $policy = new MatchPolicy(autoSaveScore: 0.90, autoSaveMargin: 1.0);

        self::assertFalse($policy->shouldAutoSave(1.0, 0.5));
        self::assertTrue($policy->shouldAutoSave(0.95, null));
    }
}
