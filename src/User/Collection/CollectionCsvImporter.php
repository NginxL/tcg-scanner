<?php

declare(strict_types=1);

namespace App\User\Collection;

use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;

/**
 * Sets the quantity of every card in the file on the given user's collection. Cards are found by their find_id; cards
 * that are not in the file stay as they are. The writes happen in one transaction. Format: docs/collection-csv.md.
 */
final readonly class CollectionCsvImporter
{
    public function __construct(
        private CollectionCsvParser $parser,
        private CollectionEntryRepositoryInterface $collection,
    ) {
    }

    /**
     * @throws Exception\InvalidCollectionCsvException when the file as a whole cannot be imported
     */
    public function import(User $user, string $path): CollectionImportResult
    {
        $parsed = $this->parser->parse($path);
        $cardIds = $this->collection->findCardIdsByFindIds(array_map(
            static fn (CollectionCsvEntry $entry): string => $entry->findId,
            $parsed->entries,
        ));

        $entries = [];
        foreach ($parsed->entries as $entry) {
            if (isset($cardIds[$entry->findId])) {
                $entries[] = new CollectionImportEntry($cardIds[$entry->findId], $entry->quantity, $entry->addedAt);
            } else {
                $parsed->skipped->add(new SkippedRow($entry->row, 'unknown card'));
            }
        }

        return new CollectionImportResult($this->collection->setQuantities($user, $entries), $parsed->skipped);
    }
}
