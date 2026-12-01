<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * A row of the import file that was not imported. The reason is a fixed text, never a value from the file.
 */
final readonly class SkippedRow
{
    /**
     * @param int $row row number as a spreadsheet shows it (the header is row 1)
     */
    public function __construct(
        public int $row,
        public string $reason,
    ) {
    }
}
