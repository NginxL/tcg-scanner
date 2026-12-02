<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Manifest;

use App\TcgCardMatching\Evaluation\EmbeddedCardCatalogInterface;
use App\User\Collection\SpreadsheetFormula;

/**
 * Reads manifest.csv (header "file,find_id") of a photo folder and checks it against the folder and the card store:
 * every problem is collected, so one run shows them all before any paid call. The find id is the key of the CSV
 * export of the collection (it can contain spaces and slashes); a leading apostrophe that the export writes in front of
 * a cell that looks like a formula is removed again, as the import does.
 */
final readonly class ManifestReader
{
    public const string FILE_NAME = 'manifest.csv';

    public function __construct(
        private EmbeddedCardCatalogInterface $catalog,
        private PhotoInspector $inspector,
    ) {
    }

    public function read(string $directory): Manifest
    {
        $path = $directory . '/' . self::FILE_NAME;
        if (! is_file($path)) {
            return new Manifest([], [\sprintf('%s not found in %s.', self::FILE_NAME, $directory)]);
        }
        $rows = $this->rows($path);
        if ($rows === null) {
            return new Manifest([], [\sprintf('The first line of %s must be the header "file,find_id".', self::FILE_NAME)]);
        }

        return $this->check($directory, $rows);
    }

    /**
     * @return list<ManifestEntry>|null null when the header is wrong
     */
    private function rows(string $path): ?array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            $columns = \is_array($header) ? $this->columns($header) : null;
            if ($columns === null) {
                return null;
            }
            $entries = [];
            for ($line = 2; ($cells = fgetcsv($handle, null, ',', '"', '')) !== false; ++$line) {
                if ($cells !== [null]) {
                    $entries[] = new ManifestEntry(
                        trim($cells[$columns['file']] ?? ''),
                        trim(SpreadsheetFormula::unescape($cells[$columns['find_id']] ?? '')),
                        $line,
                    );
                }
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }

    /**
     * @param array<int, string|null> $header
     *
     * @return array{file: int, find_id: int}|null
     */
    private function columns(array $header): ?array
    {
        $names = array_map(static fn (?string $name): string => strtolower(trim(ltrim((string) $name, "\xEF\xBB\xBF"))), $header);
        $file = array_search('file', $names, true);
        $findId = array_search('find_id', $names, true);

        return \is_int($file) && \is_int($findId) ? [
            'file' => $file,
            'find_id' => $findId,
        ] : null;
    }

    /**
     * @param list<ManifestEntry> $entries
     */
    private function check(string $directory, array $entries): Manifest
    {
        $problems = [];
        $firstLineOf = [];
        $cards = $this->catalog->lookup(array_values(array_unique(array_map(static fn (ManifestEntry $e): string => $e->findId, $entries))));
        foreach ($entries as $entry) {
            $firstLine = $firstLineOf[$entry->file] ?? null;
            $firstLineOf[$entry->file] ??= $entry->line;
            $problem = $firstLine !== null
                ? \sprintf('"%s" is listed again (first on line %d).', $entry->file, $firstLine)
                : ($this->fileProblem($directory, $entry) ?? $this->cardProblem($entry, $cards));
            if ($problem !== null) {
                $problems[] = \sprintf('Line %d: %s', $entry->line, $problem);
            }
        }

        return new Manifest($entries, $problems);
    }

    /**
     * @param array<string, bool> $cards
     */
    private function cardProblem(ManifestEntry $entry, array $cards): ?string
    {
        return match ($cards[$entry->findId] ?? null) {
            null => \sprintf('the card "%s" does not exist in the card store.', $entry->findId),
            false => \sprintf('the card "%s" has no embedding yet (run ai:store:vectorize), so it can never be found.', $entry->findId),
            true => null,
        };
    }

    private function fileProblem(string $directory, ManifestEntry $entry): ?string
    {
        if ($entry->file === '' || $entry->findId === '') {
            return 'both "file" and "find_id" are needed.';
        }
        $root = realpath($directory);
        $path = realpath($directory . '/' . $entry->file);
        if ($path === false || ! is_file($path)) {
            return \sprintf('the file "%s" does not exist.', $entry->file);
        }
        if ($root === false || ! str_starts_with($path, $root . \DIRECTORY_SEPARATOR)) {
            return \sprintf('the file "%s" is outside the photo folder.', $entry->file);
        }
        $problem = $this->inspector->problem($path);

        return $problem === null ? null : \sprintf('the file "%s" %s.', $entry->file, $problem);
    }
}
