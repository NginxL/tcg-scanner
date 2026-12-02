<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

/**
 * What the evaluation needs to know about the cards in the vector store (MongoDB): which cards exist, which of them
 * have an embedding, and where the picture of a card is.
 */
interface EmbeddedCardCatalogInterface
{
    /**
     * Number of cards that have an embedding, so that vector search can find them.
     */
    public function countEmbedded(): int;

    /**
     * True when the vector search index answers queries (it is built asynchronously after the first import).
     */
    public function isSearchIndexQueryable(): bool;

    /**
     * @param list<string> $findIds
     *
     * @return array<string, bool> for every card that exists: whether it has an embedding; unknown cards are missing
     */
    public function lookup(array $findIds): array;

    /**
     * @return list<string> the cards with an embedding, sorted by find id; limited to one game when a name is given
     */
    public function embeddedFindIds(?string $game): array;

    public function firstImageUrl(string $findId): ?string;
}
