<?php

declare(strict_types=1);

namespace App\User\Collection;

use App\User\Collection\Exception\InvalidCollectionCsvException;

/**
 * Where the columns we read are in the file. Only the header names decide, so the order is free and other columns are
 * ignored.
 */
final readonly class CollectionCsvColumns
{
    private function __construct(
        public int $findId,
        public int $quantity,
        public ?int $addedAt,
    ) {
    }

    /**
     * @param array<int, string|null> $header
     */
    public static function fromHeader(array $header): self
    {
        $positions = [];
        foreach ($header as $position => $name) {
            $positions[strtolower(trim((string) $name))] ??= $position;
        }

        $findId = $positions['find_id'] ?? null;
        $quantity = $positions['quantity'] ?? null;
        if ($findId === null || $quantity === null) {
            $missing = array_keys(array_filter([
                'find_id' => $findId,
                'quantity' => $quantity,
            ], static fn (?int $position): bool => $position === null));

            throw new InvalidCollectionCsvException(
                sprintf(
                    'The file is not a collection export: the header row has no %s column. Use a file created by "Export CSV".',
                    implode(' and no ', $missing),
                ),
                'csv.error.header_missing',
                [
                    'missing' => \count($missing) === 2 ? 'both' : implode('', $missing),
                ],
            );
        }

        return new self($findId, $quantity, $positions['added_at'] ?? null);
    }
}
