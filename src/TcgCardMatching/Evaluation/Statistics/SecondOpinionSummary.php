<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

/**
 * What the second opinion did in an evaluation. Every number counts photos with an answer.
 */
final readonly class SecondOpinionSummary
{
    /**
     * @param int $topOneBefore photos whose right card is the best candidate by the vector search alone
     * @param int $topOneAfter the same after the second opinion moved its pick to the front
     * @param int $asked photos for which it was asked (the shown candidates were not clear)
     * @param int $picked photos where it named a card
     * @param int $pickedRight of those, where the card is the right one
     */
    public function __construct(
        public int $topOneBefore,
        public int $topOneAfter,
        public int $asked,
        public int $picked,
        public int $pickedRight,
    ) {
    }

    public function pickedWrong(): int
    {
        return $this->picked - $this->pickedRight;
    }
}
