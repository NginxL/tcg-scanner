<?php

declare(strict_types=1);

namespace App\User\Collection;

final readonly class CollectionImportResult
{
    public function __construct(
        public CollectionImportCounts $counts,
        public SkippedRows $skipped,
    ) {
    }
}
