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
     * The cards use the first half of the dimensions; the second half is for the noise of a poor scan.
     */
    public const int MAX_CARDS = self::VECTOR_DIMENSIONS / 2;

    /**
     * @param int<0, 511> $position Position in cards.json, selects the dimension of the card's unit vector
     * @param non-empty-string $sha256 SHA-256 (hex) of the bytes of the sample image
     * @param int<0, 511>|null $lookalikePosition Position of the card this one looks like (its stored vector leans towards it)
     * @param float $similarity Dot product of the two stored vectors when $lookalikePosition is set (0 < s < 1)
     * @param float $scanScore The vector search score of the card's own sample image (1.0 is a perfect scan; less
     *                         makes the best candidate fall short of the auto-save score)
     */
    public function __construct(
        public int $position,
        public string $code,
        public string $rarity,
        public string $name,
        public string $imageFile,
        public string $sha256,
        public ?int $lookalikePosition = null,
        public float $similarity = 0.0,
        public float $scanScore = 1.0,
    ) {
    }

    public function findId(): string
    {
        return FindId::fromCardNumberAndRarity(new CardNumber($this->code), new Rarity($this->rarity))->value();
    }

    /**
     * The stored unit vector of the card. Without a look-alike it lies on the card's own axis: the dot product of a
     * card with itself is 1.0 and with any other card 0.0, so the vector search ranks the right card first with the
     * top score and shows no other candidate. A card that looks like another one leans towards that card's axis: the
     * dot product of the two is $similarity, so each is the other's runner-up with the score (1 + similarity) / 2.
     * Deterministic by construction.
     *
     * @return list<float>
     */
    public function vector(): array
    {
        $vector = array_fill(0, self::VECTOR_DIMENSIONS, 0.0);
        if ($this->lookalikePosition === null) {
            $vector[$this->position] = 1.0;

            return array_values($vector);
        }

        $vector[$this->lookalikePosition] = $this->similarity;
        $vector[$this->position] = sqrt(1.0 - $this->similarity ** 2);

        return array_values($vector);
    }

    /**
     * The vector the demo "recognises" in the card's sample image. It is the stored vector, turned away from it on an
     * axis that no card uses until the dot product with the stored vector is 2 * $scanScore - 1: Atlas scores a
     * dot product d as (1 + d) / 2, so the best candidate then scores exactly $scanScore.
     *
     * @return list<float>
     */
    public function queryVector(): array
    {
        $vector = $this->vector();
        if ($this->scanScore >= 1.0) {
            return $vector;
        }

        $cosine = 2.0 * $this->scanScore - 1.0;
        $query = array_map(static fn (float $x): float => $x * $cosine, $vector);
        $query[self::VECTOR_DIMENSIONS - 1 - $this->position] = sqrt(1.0 - $cosine ** 2);

        return array_values($query);
    }
}
