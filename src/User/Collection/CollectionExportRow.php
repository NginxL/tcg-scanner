<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * One line of the CSV export: a card of the user's collection with the data that identifies and describes it.
 */
final readonly class CollectionExportRow
{
    public function __construct(
        public string $findId,
        public string $game,
        public string $set,
        public string $cardNumber,
        public string $name,
        public string $rarity,
        public int $quantity,
        public \DateTimeImmutable $addedAt,
    ) {
    }
}
