<?php

declare(strict_types=1);

namespace App\User\Collection;

use App\User\Collection\Exception\InvalidCollectionCsvException;
use Symfony\Component\Clock\ClockInterface;

/**
 * Reads an import file. File-level problems (too large, not UTF-8 text, no usable header, too many rows) throw
 * InvalidCollectionCsvException before anything is imported; a bad row is skipped and reported.
 *
 * fgetcsv() reads the records (instead of CsvEncoder::decode()) because the report needs the row number of every
 * record, and decode() would hand back one array of the whole file without them.
 */
final readonly class CollectionCsvParser
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    public const int MAX_ROWS = 20000;

    public const int MAX_QUANTITY = 1_000_000;

    private const string BOM = "\xEF\xBB\xBF";

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function parse(string $path): CollectionCsvParseResult
    {
        $records = $this->records($this->readText($path));
        if (! $records->valid() || $records->current() === [null]) {
            throw new InvalidCollectionCsvException('The file is empty.', 'csv.error.empty');
        }
        $columns = CollectionCsvColumns::fromHeader($records->current());
        $records->next();

        return $this->readRows($records, $columns);
    }

    /**
     * The records of the file by row number (the header is row 1), a blank line as [null].
     *
     * @return \Generator<int, array<int, string|null>>
     */
    private function records(string $text): \Generator
    {
        $handle = fopen('php://temp', 'r+');
        \assert(\is_resource($handle));
        fwrite($handle, $text);
        rewind($handle);
        try {
            for ($row = 1; ($cells = fgetcsv($handle, null, ',', '"', '')) !== false; ++$row) {
                yield $row => $cells;
            }
        } finally {
            fclose($handle);
        }
    }

    private function readText(string $path): string
    {
        $size = filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            $megabytes = self::MAX_BYTES / 1024 / 1024;
            throw new InvalidCollectionCsvException(sprintf('The file is larger than %d MB.', $megabytes), 'csv.error.too_large', [
                'mb' => (string) $megabytes,
            ]);
        }
        $text = (string) file_get_contents($path);
        if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidCollectionCsvException('The file is not UTF-8 text. Save it as "CSV UTF-8" and try again.', 'csv.error.not_utf8');
        }

        return str_starts_with($text, self::BOM) ? substr($text, \strlen(self::BOM)) : $text;
    }

    /**
     * @param \Generator<int, array<int, string|null>> $records
     */
    private function readRows(\Generator $records, CollectionCsvColumns $columns): CollectionCsvParseResult
    {
        $entries = [];
        $skipped = new SkippedRows();
        $firstRowOf = [];
        // The header was taken from the generator already, so foreach (which rewinds it) cannot be used
        for (; $records->valid(); $records->next()) {
            $row = $records->key();
            $cells = $records->current();
            if ($row > self::MAX_ROWS + 1) {
                throw new InvalidCollectionCsvException(sprintf('The file has more than %d rows.', self::MAX_ROWS), 'csv.error.too_many_rows', [
                    'max' => (string) self::MAX_ROWS,
                ]);
            }
            if ($cells === [null]) {
                continue; // blank line
            }
            $parsed = $this->parseRow($row, $cells, $columns);
            $duplicateOf = $parsed instanceof CollectionCsvEntry ? ($firstRowOf[$parsed->findId] ?? null) : null;
            if ($duplicateOf !== null) {
                $parsed = new SkippedRow($row, sprintf('the card is already in row %d', $duplicateOf));
            }
            if ($parsed instanceof SkippedRow) {
                $skipped->add($parsed);
                continue;
            }
            $firstRowOf[$parsed->findId] = $row;
            $entries[] = $parsed;
        }

        return new CollectionCsvParseResult($entries, $skipped);
    }

    /**
     * @param array<int, string|null> $cells
     */
    private function parseRow(int $row, array $cells, CollectionCsvColumns $columns): CollectionCsvEntry|SkippedRow
    {
        $findId = isset($cells[$columns->findId]) ? SpreadsheetFormula::unescape($cells[$columns->findId]) : '';
        if ($findId === '') {
            return new SkippedRow($row, 'column find_id is missing or empty');
        }
        $quantity = trim((string) ($cells[$columns->quantity] ?? ''));
        if (preg_match('/^\d{1,7}$/', $quantity) !== 1 || (int) $quantity < 1 || (int) $quantity > self::MAX_QUANTITY) {
            return new SkippedRow($row, sprintf('quantity is not a whole number from 1 to %d', self::MAX_QUANTITY));
        }
        $addedAt = $columns->addedAt === null ? null : $this->parseDate(trim((string) ($cells[$columns->addedAt] ?? '')));

        return new CollectionCsvEntry($row, $findId, (int) $quantity, $addedAt);
    }

    /**
     * Only a complete ISO 8601 date or date and time in the past counts; everything else means "now" for a new entry.
     */
    private function parseDate(string $value): ?\DateTimeImmutable
    {
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
            if ($date !== false && \DateTimeImmutable::getLastErrors() === false && $date <= $this->clock->now()) {
                return $date->setTimezone(new \DateTimeZone('UTC'));
            }
        }

        return null;
    }
}
