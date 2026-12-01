<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * The choices of the filter form: only games, sets and rarities that occur in the user's collection.
 */
final readonly class FilterOptions
{
    /**
     * @param array<int, string> $games game id => label
     * @param array<int, string> $sets set id => label
     * @param list<string> $rarities
     */
    public function __construct(
        public array $games,
        public array $sets,
        public array $rarities,
    ) {
    }
}
