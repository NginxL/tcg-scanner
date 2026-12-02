<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

final readonly class SampleSetOptions
{
    /**
     * @param int $count number of cards in the set
     * @param int $variants photos per card
     * @param int $seed makes the choice of the cards and every distortion repeatable
     * @param string|null $game only cards of the game with this name
     * @param bool $overwrite replace an existing manifest.csv
     */
    public function __construct(
        public int $count,
        public int $variants,
        public int $seed,
        public Difficulty $difficulty,
        public ?string $game = null,
        public bool $overwrite = false,
    ) {
    }
}
