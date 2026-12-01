<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * Counts every skipped row but keeps only the first few for the report.
 */
final class SkippedRows
{
    public const int LISTED = 20;

    /**
     * @var list<SkippedRow>
     */
    private array $listed = [];

    private int $count = 0;

    public function add(SkippedRow $row): void
    {
        ++$this->count;
        if ($this->count <= self::LISTED) {
            $this->listed[] = $row;
        }
    }

    /**
     * @return list<SkippedRow>
     */
    public function listed(): array
    {
        return $this->listed;
    }

    public function count(): int
    {
        return $this->count;
    }
}
