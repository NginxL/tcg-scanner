<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Entity\TcgCard;

final readonly class MatchResultCandidate
{
    public function __construct(
        public float $score,
        public TcgCard $card,
    ) {
    }
}
