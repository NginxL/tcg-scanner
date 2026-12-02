<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

/**
 * What the matcher answered for one photo: the raw candidates (before the cut of MatchCardUseCase), best first, or the
 * reason why there is no answer.
 */
final readonly class PhotoOutcome
{
    /**
     * @param list<ScoredCard> $candidates best score first
     */
    public function __construct(
        public string $file,
        public string $expected,
        public array $candidates,
        public ?string $error = null,
    ) {
    }

    public function failed(): bool
    {
        return $this->error !== null;
    }

    public function top1(): ?ScoredCard
    {
        return $this->candidates[0] ?? null;
    }

    public function top2Score(): ?float
    {
        return ($this->candidates[1] ?? null)?->score;
    }

    /**
     * @return int|null 1 for the best candidate; null when the right card is not among the candidates
     */
    public function rankOfExpected(): ?int
    {
        foreach ($this->candidates as $index => $candidate) {
            if ($candidate->findId === $this->expected) {
                return $index + 1;
            }
        }

        return null;
    }

    public function expectedScore(): ?float
    {
        foreach ($this->candidates as $candidate) {
            if ($candidate->findId === $this->expected) {
                return $candidate->score;
            }
        }

        return null;
    }

    public function bestWrongScore(): ?float
    {
        foreach ($this->candidates as $candidate) {
            if ($candidate->findId !== $this->expected) {
                return $candidate->score;
            }
        }

        return null;
    }

    /**
     * Score of the best candidate minus the score of the second one, null with fewer than two candidates.
     */
    public function margin(): ?float
    {
        $first = $this->top1();
        $second = $this->candidates[1] ?? null;

        return ! $first instanceof \App\TcgCardMatching\Evaluation\Statistics\ScoredCard || $second === null ? null : $first->score - $second->score;
    }

    public function isHit(): bool
    {
        return $this->rankOfExpected() === 1;
    }
}
