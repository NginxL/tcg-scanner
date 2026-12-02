<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

final readonly class EvaluationSummary
{
    /**
     * @param int $photos photos asked about, `failed` of them without an answer
     * @param int $evaluated photos with an answer; every rate below is a share of this number
     * @param array<int, int> $hitsWithin K => photos whose right card is among the K best candidates
     * @param int $expectedMissing photos whose right card is not among the candidates at all
     * @param ScoreDistribution|null $expectedScore score of the right card (photos where it is a candidate)
     * @param ScoreDistribution|null $bestWrongScore score of the best wrong candidate
     * @param ScoreDistribution|null $marginHits best minus second score, for photos where the best candidate is right
     * @param ScoreDistribution|null $marginMisses the same for photos where the best candidate is wrong
     * @param list<ThresholdRow> $thresholds
     * @param SecondOpinionSummary|null $secondOpinion null when no second opinion was used
     * @param list<ThresholdRow> $thresholdsAfter the same table after the second opinion (empty without one)
     */
    public function __construct(
        public int $photos,
        public int $failed,
        public int $evaluated,
        public array $hitsWithin,
        public int $expectedMissing,
        public ?ScoreDistribution $expectedScore,
        public ?ScoreDistribution $bestWrongScore,
        public ?ScoreDistribution $marginHits,
        public ?ScoreDistribution $marginMisses,
        public array $thresholds,
        public ?SecondOpinionSummary $secondOpinion = null,
        public array $thresholdsAfter = [],
    ) {
    }

    public function rate(int $count): float
    {
        return $this->evaluated === 0 ? 0.0 : $count / $this->evaluated;
    }
}
