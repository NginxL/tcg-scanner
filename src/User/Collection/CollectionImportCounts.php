<?php

declare(strict_types=1);

namespace App\User\Collection;

final readonly class CollectionImportCounts
{
    public function __construct(
        public int $created,
        public int $updated,
        public int $unchanged,
    ) {
    }
}
