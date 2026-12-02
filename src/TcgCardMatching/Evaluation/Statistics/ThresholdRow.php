<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

/**
 * What the scan page would have done with the photos if only candidates above `threshold` counted: one candidate is
 * saved without a question (`autoSaved`, `autoSavedCorrect` of them the right card), several are offered to pick from
 * (`offered`, in `offeredWithExpected` of those cases the right card is in the list), none is "no match".
 */
final readonly class ThresholdRow
{
    public function __construct(
        public float $threshold,
        public int $autoSaved,
        public int $autoSavedCorrect,
        public int $offered,
        public int $offeredWithExpected,
        public int $noMatch,
    ) {
    }

    public function autoSavedWrong(): int
    {
        return $this->autoSaved - $this->autoSavedCorrect;
    }
}
