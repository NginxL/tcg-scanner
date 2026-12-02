<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

use App\TcgCardMatching\MatchPolicy;

/**
 * Turns the answers for a photo set into the numbers of the evaluation report. Photos without an answer (provider or
 * photo errors) are counted apart and left out of every rate.
 */
final readonly class EvaluationStatistics
{
    public function __construct(
        private MatchPolicy $policy,
    ) {
    }

    /**
     * Auto-save scores of the table: 0.80 to 0.98 in steps of 0.01.
     *
     * @return list<float>
     */
    public static function thresholds(): array
    {
        return array_map(static fn (int $hundredths): float => $hundredths / 100, range(80, 98));
    }

    /**
     * @param list<PhotoOutcome> $outcomes
     * @param list<int> $ks the K of the "right card among the K best" rates
     */
    public function summarise(array $outcomes, array $ks): EvaluationSummary
    {
        $answered = array_values(array_filter($outcomes, static fn (PhotoOutcome $o): bool => ! $o->failed()));

        return new EvaluationSummary(
            \count($outcomes),
            \count($outcomes) - \count($answered),
            \count($answered),
            $this->hitsWithin($answered, $ks),
            \count(array_filter($answered, static fn (PhotoOutcome $o): bool => $o->rankOfExpected() === null)),
            ScoreDistribution::fromValues($this->values($answered, static fn (PhotoOutcome $o): ?float => $o->expectedScore())),
            ScoreDistribution::fromValues($this->values($answered, static fn (PhotoOutcome $o): ?float => $o->bestWrongScore())),
            ScoreDistribution::fromValues($this->values($answered, static fn (PhotoOutcome $o): ?float => $o->isHit() ? $o->margin() : null)),
            ScoreDistribution::fromValues($this->values($answered, static fn (PhotoOutcome $o): ?float => $o->isHit() ? null : $o->margin())),
            array_map(fn (float $threshold): ThresholdRow => $this->thresholdRow($answered, $threshold), self::thresholds()),
        );
    }

    /**
     * @param list<PhotoOutcome> $answered
     * @param list<int> $ks
     *
     * @return array<int, int>
     */
    private function hitsWithin(array $answered, array $ks): array
    {
        $hits = [];
        foreach ($ks as $k) {
            $hits[$k] = \count(array_filter($answered, static fn (PhotoOutcome $o): bool => ($o->rankOfExpected() ?? \PHP_INT_MAX) <= $k));
        }

        return $hits;
    }

    /**
     * @param list<PhotoOutcome> $answered
     * @param \Closure(PhotoOutcome): ?float $pick
     *
     * @return list<float>
     */
    private function values(array $answered, \Closure $pick): array
    {
        return array_values(array_filter(array_map($pick, $answered), static fn (?float $value): bool => $value !== null));
    }

    /**
     * Replays the web's decision (MatchPolicy: shown above MATCH_MIN_SCORE, at most MATCH_MAX_CANDIDATES, auto-saved
     * from the score `$autoSaveScore` with MATCH_AUTO_SAVE_MARGIN to the runner-up) with another auto-save score.
     *
     * @param list<PhotoOutcome> $answered
     */
    private function thresholdRow(array $answered, float $autoSaveScore): ThresholdRow
    {
        $policy = new MatchPolicy($this->policy->minScore, $this->policy->maxCandidates, $autoSaveScore, $this->policy->autoSaveMargin);
        $saved = [];
        $offered = [];
        $noMatch = 0;
        foreach ($answered as $outcome) {
            $shown = $this->shown($outcome, $policy);
            if ($shown === []) {
                ++$noMatch;
            } elseif ($policy->shouldAutoSave($shown[0]->score, ($shown[1] ?? null)?->score)) {
                $saved[] = $outcome;
            } else {
                $offered[] = [$outcome, \count($shown)];
            }
        }

        return new ThresholdRow(
            $autoSaveScore,
            \count($saved),
            \count(array_filter($saved, static fn (PhotoOutcome $o): bool => $o->isHit())),
            \count($offered),
            \count(array_filter($offered, static fn (array $pair): bool => ($pair[0]->rankOfExpected() ?? \PHP_INT_MAX) <= $pair[1])),
            $noMatch,
        );
    }

    /**
     * @return list<ScoredCard> what the web would show for the photo, best first
     */
    private function shown(PhotoOutcome $outcome, MatchPolicy $policy): array
    {
        $shown = array_values(array_filter($outcome->candidates, static fn (ScoredCard $c): bool => $policy->isShown($c->score)));

        return \array_slice($shown, 0, $policy->maxCandidates);
    }
}
