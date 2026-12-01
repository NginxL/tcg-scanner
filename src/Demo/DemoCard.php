<?php

declare(strict_types=1);

namespace App\Demo;

use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;

/**
 * One invented sample card of the demo environment.
 */
final readonly class DemoCard
{
    /**
     * Dimension of the MongoDB vector search index (see App\Shared\TcgCard\Document\TcgCard).
     */
    public const int VECTOR_DIMENSIONS = 1024;

    /**
     * @param int<0, 1023> $position Position in cards.json, selects the dimension of the card's unit vector
     * @param non-empty-string $sha256 SHA-256 (hex) of the bytes of the sample image
     */
    public function __construct(
        public int $position,
        public string $code,
        public string $rarity,
        public string $name,
        public string $imageFile,
        public string $sha256,
    ) {
    }

    public function findId(): string
    {
        return FindId::fromCardNumberAndRarity(new CardNumber($this->code), new Rarity($this->rarity))->value();
    }

    /**
     * Unit vector along the card's own axis: the dot product of a card with itself is 1.0 and with any other card
     * 0.0, so the vector search ranks the right card first with the top score. Deterministic by construction.
     *
     * @return list<float>
     */
    /**
     * The unit vector of this card's position: orthogonal to the vector of every other card.
     *
     * @return list<float>
     */
    public function vector(): array
    {
        return array_map(fn (int $dimension): float => $dimension === $this->position ? 1.0 : 0.0, range(0, self::VECTOR_DIMENSIONS - 1));
    }
}
