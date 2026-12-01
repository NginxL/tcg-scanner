<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * A valid row of the import file, not yet matched to a card.
 */
final readonly class CollectionCsvEntry
{
    public function __construct(
        public int $row,
        public string $findId,
        public int $quantity,
        public ?\DateTimeImmutable $addedAt,
    ) {
    }
}
