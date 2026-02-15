<?php

declare(strict_types=1);

namespace App\Dto;

final class MarketContextDto
{
    public function __construct(
        public bool $isShiny = false,
        public bool $isFirstEdition = false,
    ) {}
}
