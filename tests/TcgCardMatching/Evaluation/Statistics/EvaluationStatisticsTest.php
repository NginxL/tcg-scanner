<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Statistics;

use App\TcgCardMatching\Evaluation\Statistics\EvaluationStatistics;
use App\TcgCardMatching\Evaluation\Statistics\EvaluationSummary;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Evaluation\Statistics\ScoreDistribution;
use App\TcgCardMatching\Evaluation\Statistics\ThresholdRow;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Support\At;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EvaluationStatistics::class)]
#[UsesClass(EvaluationSummary::class)]
#[UsesClass(PhotoOutcome::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(ScoreDistribution::class)]
#[UsesClass(ThresholdRow::class)]
final class EvaluationStatisticsTest extends TestCase
{
    private const float DELTA = 0.000001;

    public function testCountsPhotosAndLeavesPhotosWithoutAnAnswerOutOfTheRates(): void
    {
        $summary = $this->summary();

        self::assertSame(9, $summary->photos);
        self::assertSame(1, $summary->failed);
        self::assertSame(8, $summary->evaluated);
    }

    public function testHitRatesWithinTopK(): void
    {
        $summary = $this->summary();

        self::assertSame([
            1 => 4,
            3 => 5,
            5 => 6,
        ], $summary->hitsWithin);
        self::assertEqualsWithDelta(0.5, $summary->rate($summary->hitsWithin[1]), self::DELTA);
        self::assertEqualsWithDelta(0.75, $summary->rate($summary->hitsWithin[5]), self::DELTA);
        self::assertSame(2, $summary->expectedMissing);
    }

    public function testScoreOfTheRightCardAndOfTheBestWrongCard(): void
    {
        $summary = $this->summary();

        $right = $summary->expectedScore;
        self::assertInstanceOf(ScoreDistribution::class, $right);
        self::assertSame(6, $right->count);
        self::assertEqualsWithDelta(0.84, $right->min, self::DELTA);
        self::assertEqualsWithDelta(0.8775, $right->q1, self::DELTA);
        self::assertEqualsWithDelta(0.905, $right->median, self::DELTA);
        self::assertEqualsWithDelta(0.94, $right->q3, self::DELTA);
        self::assertEqualsWithDelta(0.97, $right->max, self::DELTA);

        $wrong = $summary->bestWrongScore;
        self::assertInstanceOf(ScoreDistribution::class, $wrong);
        self::assertSame(6, $wrong->count);
        self::assertEqualsWithDelta(0.82, $wrong->q1, self::DELTA);
        self::assertEqualsWithDelta(0.89, $wrong->median, self::DELTA);
        self::assertEqualsWithDelta(0.915, $wrong->q3, self::DELTA);
    }

    public function testMarginOfTheBestOverTheSecondCandidateForHitsAndMisses(): void
    {
        $summary = $this->summary();

        $hits = $summary->marginHits;
        self::assertInstanceOf(ScoreDistribution::class, $hits);
        self::assertSame(3, $hits->count, 'photo 7 has one candidate and no margin');
        self::assertEqualsWithDelta(0.085, $hits->q1, self::DELTA);
        self::assertEqualsWithDelta(0.15, $hits->median, self::DELTA);
        self::assertEqualsWithDelta(0.31, $hits->q3, self::DELTA);

        $misses = $summary->marginMisses;
        self::assertInstanceOf(ScoreDistribution::class, $misses);
        self::assertSame(3, $misses->count, 'photo 6 has no candidates and no margin');
        self::assertEqualsWithDelta(0.01, $misses->median, self::DELTA);
        self::assertEqualsWithDelta(0.22, $misses->q3, self::DELTA);
    }

    public function testThresholdTableRunsFromEightyToNinetyEightHundredths(): void
    {
        $thresholds = array_map(static fn (ThresholdRow $row): float => $row->threshold, $this->summary()->thresholds);

        self::assertCount(19, $thresholds);
        self::assertEqualsWithDelta(0.80, $thresholds[0], self::DELTA);
        self::assertEqualsWithDelta(0.85, $thresholds[5], self::DELTA);
        self::assertEqualsWithDelta(0.98, $thresholds[18], self::DELTA);
    }

    public function testThresholdRowSplitsPhotosIntoAutoSavedOfferedAndNoMatch(): void
    {
        $rows = [];
        foreach ($this->summary()->thresholds as $row) {
            $rows[number_format($row->threshold, 2)] = $row;
        }

        // Shown (above 0.85): p1, p5, p8 one candidate; p2, p3, p4 several; p6, p7 none. Margin 0.03 to the runner-up.
        $current = At::of($rows, '0.90');
        self::assertSame([3, 2, 1, 3, 3, 2], [$current->autoSaved, $current->autoSavedCorrect, $current->autoSavedWrong(), $current->offered, $current->offeredWithExpected, $current->noMatch]);

        // p5 (wrong, 0.93) is no longer auto-saved; its right card is not shown
        $stricter = At::of($rows, '0.94');
        self::assertSame([2, 2, 0, 4, 3, 2], [$stricter->autoSaved, $stricter->autoSavedCorrect, $stricter->autoSavedWrong(), $stricter->offered, $stricter->offeredWithExpected, $stricter->noMatch]);

        $strict = At::of($rows, '0.96');
        self::assertSame([1, 1, 0, 5, 4, 2], [$strict->autoSaved, $strict->autoSavedCorrect, $strict->autoSavedWrong(), $strict->offered, $strict->offeredWithExpected, $strict->noMatch]);

        $strictest = At::of($rows, '0.98');
        self::assertSame([0, 0, 0, 6, 5, 2], [$strictest->autoSaved, $strictest->autoSavedCorrect, $strictest->autoSavedWrong(), $strictest->offered, $strictest->offeredWithExpected, $strictest->noMatch]);
    }

    public function testThresholdRowUsesTheShownLimitAndTheMarginOfThePolicy(): void
    {
        $summary = new EvaluationStatistics(new MatchPolicy(minScore: 0.7, autoSaveMargin: 0.2), new RerankSettings())->summarise($this->outcomes(), [1]);
        $rows = [];
        foreach ($summary->thresholds as $row) {
            $rows[number_format($row->threshold, 2)] = $row;
        }

        // Shown above 0.70: p1 now has a runner-up (0.80, margin 0.15 < 0.2) and is offered, p7 (0.84 < 0.90) is offered,
        // p5 and p8 are auto-saved, p6 has nothing
        $row = At::of($rows, '0.90');
        self::assertSame([2, 1, 1, 5, 5, 1], [$row->autoSaved, $row->autoSavedCorrect, $row->autoSavedWrong(), $row->offered, $row->offeredWithExpected, $row->noMatch]);
    }

    public function testNothingAnsweredGivesEmptyStatistics(): void
    {
        $summary = new EvaluationStatistics(new MatchPolicy(), new RerankSettings())->summarise([new PhotoOutcome('p', 'A', [], 'failed')], [1, 5]);

        self::assertSame(0, $summary->evaluated);
        self::assertSame([
            1 => 0,
            5 => 0,
        ], $summary->hitsWithin);
        self::assertNull($summary->expectedScore);
        self::assertNull($summary->marginHits);
        self::assertEqualsWithDelta(0.0, $summary->rate(0), self::DELTA);
    }

    public function testWithoutASecondOpinionThereAreNoNumbersForIt(): void
    {
        $summary = $this->summary();

        self::assertNull($summary->secondOpinion);
        self::assertSame([], $summary->thresholdsAfter);
    }

    public function testSecondOpinionNumbersCountAskedPickedRightAndWrongAndTheRateOfTheBestCandidate(): void
    {
        $summary = new EvaluationStatistics(new MatchPolicy(), new RerankSettings())->summarise($this->outcomesWithSecondOpinion(), [1], true);

        $opinion = $summary->secondOpinion ?? self::fail('no second opinion numbers');
        // Before: p1 (A first) and p4 (A first) are hits. After: p2 picked A (hit), p3 picked B (wrong, still no hit) and p4 stays.
        self::assertSame(2, $opinion->topOneBefore);
        self::assertSame(3, $opinion->topOneAfter);
        self::assertSame(3, $opinion->asked);
        self::assertSame(2, $opinion->picked);
        self::assertSame(1, $opinion->pickedRight);
        self::assertSame(1, $opinion->pickedWrong());
    }

    public function testTheTableAfterTheSecondOpinionSavesAPickAndMovesItToTheFront(): void
    {
        $summary = new EvaluationStatistics(new MatchPolicy(), new RerankSettings('ocr', true))->summarise($this->outcomesWithSecondOpinion(), [1], true);

        $before = $this->rowAt($summary->thresholds, '0.90');
        $after = $this->rowAt($summary->thresholdsAfter, '0.90');
        // p1 is clear (0.97, margin .07) and saved in both tables; p2, p3 and p4 are not clear (margin .01)
        self::assertSame([1, 1, 0, 3, 3, 0], [$before->autoSaved, $before->autoSavedCorrect, $before->autoSavedWrong(), $before->offered, $before->offeredWithExpected, $before->noMatch]);
        self::assertSame([3, 2, 1, 1, 1, 0], [$after->autoSaved, $after->autoSavedCorrect, $after->autoSavedWrong(), $after->offered, $after->offeredWithExpected, $after->noMatch], 'p2 saved right, p3 saved wrong, p4 (not sure) still offered');
    }

    public function testWithoutSavingAPickItOnlyMovesToTheFrontOfTheOfferedCandidates(): void
    {
        $summary = new EvaluationStatistics(new MatchPolicy(), new RerankSettings('ocr', false))->summarise($this->outcomesWithSecondOpinion(), [1], true);

        $after = $this->rowAt($summary->thresholdsAfter, '0.90');
        self::assertSame([1, 1, 0, 3, 3, 0], [$after->autoSaved, $after->autoSavedCorrect, $after->autoSavedWrong(), $after->offered, $after->offeredWithExpected, $after->noMatch]);
    }

    /**
     * p1 clear, A first | p2 not clear, A second, the second opinion picks A | p3 not clear, A second, it picks B (wrong)
     * | p4 not clear, A first, not sure | p5 failed.
     *
     * @return list<PhotoOutcome>
     */
    private function outcomesWithSecondOpinion(): array
    {
        return [
            $this->outcome('p1', [
                'A' => 0.97,
                'B' => 0.90,
            ]),
            $this->outcome('p2', [
                'B' => 0.93,
                'A' => 0.92,
            ], new RerankVerdict('A', 'ocr')),
            $this->outcome('p3', [
                'C' => 0.93,
                'A' => 0.92,
                'B' => 0.91,
            ], new RerankVerdict('B', 'ocr')),
            $this->outcome('p4', [
                'A' => 0.91,
                'B' => 0.90,
            ], RerankVerdict::undecided('ocr', 'nothing read')),
            new PhotoOutcome('p5', 'A', [], 'failed'),
        ];
    }

    /**
     * @param list<ThresholdRow> $rows
     */
    private function rowAt(array $rows, string $threshold): ThresholdRow
    {
        foreach ($rows as $row) {
            if (number_format($row->threshold, 2) === $threshold) {
                return $row;
            }
        }

        self::fail('no row for ' . $threshold);
    }

    /**
     * Eight photos with known ranks and scores (the right card is always "A") and one photo without an answer:
     *   1 hit, margin .15 | 2 hit, margin .02 | 3 right card second | 4 right card fourth
     *   5 right card missing | 6 no candidates | 7 hit, single candidate | 8 hit, margin .47
     *
     * @return list<PhotoOutcome>
     */
    private function outcomes(): array
    {
        return [
            $this->outcome('p1', [
                'A' => 0.95,
                'B' => 0.80,
                'C' => 0.70,
            ]),
            $this->outcome('p2', [
                'A' => 0.90,
                'B' => 0.88,
            ]),
            $this->outcome('p3', [
                'B' => 0.92,
                'A' => 0.91,
                'C' => 0.60,
            ]),
            $this->outcome('p4', [
                'B' => 0.90,
                'C' => 0.89,
                'D' => 0.88,
                'A' => 0.87,
            ]),
            $this->outcome('p5', [
                'B' => 0.93,
                'C' => 0.50,
            ]),
            $this->outcome('p6', []),
            $this->outcome('p7', [
                'A' => 0.84,
            ]),
            $this->outcome('p8', [
                'A' => 0.97,
                'B' => 0.50,
            ]),
            new PhotoOutcome('p9', 'A', [], 'The recognition service is unavailable'),
        ];
    }

    /**
     * @param array<string, float> $scores
     */
    private function outcome(string $file, array $scores, ?RerankVerdict $verdict = null): PhotoOutcome
    {
        $candidates = [];
        foreach ($scores as $findId => $score) {
            $candidates[] = new ScoredCard((string) $findId, $score);
        }

        return new PhotoOutcome($file, 'A', $candidates, null, $verdict);
    }

    private function summary(): EvaluationSummary
    {
        return new EvaluationStatistics(new MatchPolicy(), new RerankSettings())->summarise($this->outcomes(), [1, 3, 5]);
    }
}
