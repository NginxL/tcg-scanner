<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

final readonly class ScoredCard
{
    public function __construct(
        public string $findId,
        public float $score,
    ) {
    }
}
