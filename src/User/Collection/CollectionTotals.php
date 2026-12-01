<?php

declare(strict_types=1);

namespace App\User\Collection;

final readonly class CollectionTotals
{
    public function __construct(
        public int $distinctCards,
        public int $copies,
    ) {
    }
}
