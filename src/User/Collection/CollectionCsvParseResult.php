<?php

declare(strict_types=1);

namespace App\User\Collection;

final readonly class CollectionCsvParseResult
{
    /**
     * @param list<CollectionCsvEntry> $entries
     */
    public function __construct(
        public array $entries,
        public SkippedRows $skipped,
    ) {
    }
}
