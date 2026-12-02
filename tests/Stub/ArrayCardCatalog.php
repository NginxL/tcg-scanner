<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use App\TcgCardMatching\Evaluation\EmbeddedCardCatalogInterface;

/**
 * A card catalog held in arrays, for the tests of the evaluation commands.
 */
final readonly class ArrayCardCatalog implements EmbeddedCardCatalogInterface
{
    /**
     * @param array<string, bool> $cards find id => has an embedding
     * @param array<string, string> $imageUrls find id => url of the first picture
     * @param array<string, list<string>> $games game name => find ids of its cards
     */
    public function __construct(
        private array $cards,
        private array $imageUrls = [],
        private bool $queryable = true,
        private array $games = [],
    ) {
    }

    #[\Override]
    public function countEmbedded(): int
    {
        return \count(array_filter($this->cards));
    }

    #[\Override]
    public function isSearchIndexQueryable(): bool
    {
        return $this->queryable;
    }

    /**
     * @param list<string> $findIds
     *
     * @return array<string, bool>
     */
    #[\Override]
    public function lookup(array $findIds): array
    {
        return array_intersect_key($this->cards, array_flip($findIds));
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function embeddedFindIds(?string $game): array
    {
        $findIds = array_keys(array_filter($this->cards));
        if ($game !== null) {
            $findIds = array_values(array_intersect($findIds, $this->games[$game] ?? []));
        }
        sort($findIds);

        return $findIds;
    }

    #[\Override]
    public function firstImageUrl(string $findId): ?string
    {
        return $this->imageUrls[$findId] ?? null;
    }
}
