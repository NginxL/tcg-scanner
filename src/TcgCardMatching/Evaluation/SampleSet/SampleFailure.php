<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

final readonly class SampleFailure
{
    public function __construct(
        public string $findId,
        public string $reason,
    ) {
    }
}
