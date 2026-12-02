<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Rerank\RerankSettings;

/**
 * Turns the answers for a photo set into the numbers of the evaluation report. Photos without an answer (provider or
 * photo errors) are counted apart and left out of every rate.
 */
final readonly class EvaluationStatistics
{
    private const string SAVED = 'saved';

    private const string OFFERED = 'offered';

    private const string NO_MATCH = 'none';

    public function __construct(
        private MatchPolicy $policy,
        private RerankSettings $rerankSettings,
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
     * @param bool $secondOpinion whether the run used a second opinion (adds its numbers and the table after it)
     */
    public function summarise(array $outcomes, array $ks, bool $secondOpinion = false): EvaluationSummary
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
            $secondOpinion ? $this->secondOpinionSummary($answered) : null,
            $secondOpinion ? array_map(fn (float $threshold): ThresholdRow => $this->thresholdRow($answered, $threshold, true), self::thresholds()) : [],
        );
    }

    /**
     * @param list<PhotoOutcome> $answered
     */
    private function secondOpinionSummary(array $answered): SecondOpinionSummary
    {
        $asked = array_filter($answered, static fn (PhotoOutcome $o): bool => $o->secondOpinion instanceof \App\TcgCardMatching\Rerank\RerankVerdict);
        $picked = array_filter($asked, static fn (PhotoOutcome $o): bool => $o->pickedFindId() !== null);

        return new SecondOpinionSummary(
            \count(array_filter($answered, static fn (PhotoOutcome $o): bool => $o->isHit())),
            \count(array_filter($answered, static fn (PhotoOutcome $o): bool => $o->withPickedFirst()->isHit())),
            \count($asked),
            \count($picked),
            \count(array_filter($picked, static fn (PhotoOutcome $o): bool => $o->pickedFindId() === $o->expected)),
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
     * With $afterSecondOpinion a photo that is not clear under this score gets the pick of its second opinion (if it has
     * one): the picked card moves to the front and, with MATCH_RERANK_AUTO_SAVE, is saved. The second opinion was asked
     * under the configured score only, so rows above it leave out the photos that the configured score already saved.
     *
     * @param list<PhotoOutcome> $answered
     */
    private function thresholdRow(array $answered, float $autoSaveScore, bool $afterSecondOpinion = false): ThresholdRow
    {
        $policy = new MatchPolicy($this->policy->minScore, $this->policy->maxCandidates, $autoSaveScore, $this->policy->autoSaveMargin);
        $placed = array_map(fn (PhotoOutcome $o): array => $this->place($o, $policy, $afterSecondOpinion), $answered);
        $saved = array_filter($placed, static fn (array $p): bool => $p[0] === self::SAVED);
        $offered = array_filter($placed, static fn (array $p): bool => $p[0] === self::OFFERED);

        return new ThresholdRow(
            $autoSaveScore,
            \count($saved),
            \count(array_filter($saved, static fn (array $p): bool => $p[1]->isHit())),
            \count($offered),
            \count(array_filter($offered, static fn (array $p): bool => ($p[1]->rankOfExpected() ?? \PHP_INT_MAX) <= $p[2])),
            \count(array_filter($placed, static fn (array $p): bool => $p[0] === self::NO_MATCH)),
        );
    }

    /**
     * What the web does with one photo under a policy.
     *
     * @return array{string, PhotoOutcome, int} saved, offered or no match; the photo as the web then shows it (the pick
     *                                          of the second opinion in front); the number of candidates shown
     */
    private function place(PhotoOutcome $outcome, MatchPolicy $policy, bool $afterSecondOpinion): array
    {
        $shown = $this->shown($outcome, $policy);
        if ($shown === []) {
            return [self::NO_MATCH, $outcome, 0];
        }
        if ($policy->shouldAutoSave($shown[0]->score, ($shown[1] ?? null)?->score)) {
            return [self::SAVED, $outcome, \count($shown)];
        }
        if (! $afterSecondOpinion) {
            return [self::OFFERED, $outcome, \count($shown)];
        }

        return [$outcome->pickedFindId() !== null && $this->rerankSettings->autoSave ? self::SAVED : self::OFFERED, $outcome->withPickedFirst(), \count($shown)];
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
