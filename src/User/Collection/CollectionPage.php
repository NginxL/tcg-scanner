<?php

declare(strict_types=1);

namespace App\User\Collection;

use App\User\Entity\CollectionEntry;

final readonly class CollectionPage
{
    /**
     * @param list<CollectionEntry> $entries the entries of this page
     * @param int $total number of entries that match the filter, over all pages
     */
    public function __construct(
        public array $entries,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->pageCount();
    }
}
