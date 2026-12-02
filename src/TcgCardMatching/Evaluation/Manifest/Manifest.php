<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Manifest;

final readonly class Manifest
{
    /**
     * @param list<ManifestEntry> $entries in the order of the file
     * @param list<string> $problems one sentence per problem, with the line number
     */
    public function __construct(
        public array $entries,
        public array $problems,
    ) {
    }

    public function isValid(): bool
    {
        return $this->problems === [] && $this->entries !== [];
    }

    /**
     * The entries in a fixed order (by file name), so that two runs over the same folder ask in the same order, and
     * --limit takes the same photos.
     *
     * @return list<ManifestEntry>
     */
    public function sorted(?int $limit = null): array
    {
        $entries = $this->entries;
        usort($entries, static fn (ManifestEntry $a, ManifestEntry $b): int => strcmp($a->file, $b->file));

        return $limit === null ? $entries : \array_slice($entries, 0, $limit);
    }
}
