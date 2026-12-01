<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * An entry to write: the card (database id), the quantity to set and the date for a new entry (null: now).
 */
final readonly class CollectionImportEntry
{
    public function __construct(
        public int $cardId,
        public int $quantity,
        public ?\DateTimeImmutable $addedAt,
    ) {
    }
}
