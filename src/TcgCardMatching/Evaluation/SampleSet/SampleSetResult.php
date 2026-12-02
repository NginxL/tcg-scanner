<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

final readonly class SampleSetResult
{
    /**
     * @param int $cards cards that got photos
     * @param int $photos photos written
     * @param list<SampleFailure> $failures cards that were skipped, with the reason
     */
    public function __construct(
        public int $cards,
        public int $photos,
        public array $failures,
    ) {
    }
}
