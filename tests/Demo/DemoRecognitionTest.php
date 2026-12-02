<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\DemoCard;
use App\Demo\DemoCatalog;
use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\MatchPolicy;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the demo shows for each sample card with the default MatchPolicy: the scores of the vector search are worked
 * out here from the stored vectors (Atlas scores a dot product d as (1 + d) / 2) and run through the policy, which is
 * the decision the scan page gets as "autoSave". Needs no database.
 */
#[CoversNothing]
final class DemoRecognitionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<array{string, float}>, bool}>
     */
    public static function samples(): iterable
    {
        yield 'a clear single match' => ['Cinder Fox', [['Cinder Fox', 1.0]], true];
        yield 'a clear winner with a weaker look-alike' => ['Tidal Warden', [['Tidal Warden', 1.0], ['Velvet Tide', 0.9]], true];
        yield 'the same pair the other way round' => ['Velvet Tide', [['Velvet Tide', 1.0], ['Tidal Warden', 0.9]], true];
        yield 'two look-alikes that cannot be told apart' => ['Glass Comet', [['Glass Comet', 1.0], ['Quartz Sprite', 0.985]], false];
        yield 'the same pair the other way round, not sure' => ['Quartz Sprite', [['Quartz Sprite', 1.0], ['Glass Comet', 0.985]], false];
        yield 'a poor scan of a single card' => ['Salt Pilgrim', [['Salt Pilgrim', 0.87]], false];
    }

    /**
     * @param list<array{string, float}> $expectedCandidates name and score, best first
     */
    #[DataProvider('samples')]
    public function testEachSampleCardGivesItsCandidateListAndDecision(string $name, array $expectedCandidates, bool $autoSave): void
    {
        $policy = new MatchPolicy();
        $shown = $this->shownCandidates($this->card($name), $policy);

        self::assertSame(array_column($expectedCandidates, 0), array_column($shown, 0));
        foreach ($expectedCandidates as $index => [, $score]) {
            self::assertEqualsWithDelta($score, ($shown[$index] ?? self::fail('Candidate ' . $index . ' is missing'))[1], 1e-9);
        }
        self::assertSame($autoSave, $policy->shouldAutoSave(($shown[0] ?? self::fail('No candidate'))[1], $shown[1][1] ?? null));
    }

    public function testEverySampleCardIsItsOwnBestCandidateWithTheScoreOfItsImage(): void
    {
        foreach (new DemoCatalog(__DIR__ . '/../../demo', 'demo')->cards() as $card) {
            $shown = $this->shownCandidates($card, new MatchPolicy());

            $best = $shown[0] ?? self::fail('No candidate for ' . $card->name);
            self::assertSame($card->name, $best[0]);
            self::assertEqualsWithDelta($card->scanScore, $best[1], 1e-9);
        }
    }

    public function testTheDemoNeedsTheMinimumScoreBelowTheLookalikeScore(): void
    {
        // The look-alike of Tidal Warden scores 0.9: a stricter minimum leaves one candidate and no "Wrong card"
        self::assertCount(1, $this->shownCandidates($this->card('Tidal Warden'), new MatchPolicy(minScore: 0.95)));
        self::assertCount(2, $this->shownCandidates($this->card('Tidal Warden'), new MatchPolicy(minScore: 0.85)));
    }

    public function testTheCandidateLimitAppliesToTheDemoToo(): void
    {
        self::assertCount(1, $this->shownCandidates($this->card('Glass Comet'), new MatchPolicy(maxCandidates: 1)));
    }

    public function testAnInvalidSettingDoesNotReachTheDemo(): void
    {
        $this->expectException(InvalidMatchSettingsException::class);

        new MatchPolicy(maxCandidates: 0);
    }

    private function card(string $name): DemoCard
    {
        foreach (new DemoCatalog(__DIR__ . '/../../demo', 'demo')->cards() as $card) {
            if ($card->name === $name) {
                return $card;
            }
        }

        self::fail('No sample card named ' . $name);
    }

    /**
     * The vector search of the demo: every stored vector scored against the vector of the scanned card's image, then
     * the policy's minimum and limit.
     *
     * @return list<array{string, float}> name and score, best first
     */
    private function shownCandidates(DemoCard $scanned, MatchPolicy $policy): array
    {
        $query = $scanned->queryVector();
        $scores = [];
        foreach (new DemoCatalog(__DIR__ . '/../../demo', 'demo')->cards() as $card) {
            $dot = array_sum(array_map(static fn (float $a, float $b): float => $a * $b, $query, $card->vector()));
            $scores[] = [$card->name, (1 + $dot) / 2];
        }
        usort($scores, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        $shown = array_values(array_filter($scores, static fn (array $row): bool => $policy->isShown($row[1])));

        return \array_slice($shown, 0, $policy->maxCandidates);
    }
}
