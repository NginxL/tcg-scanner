<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Reader;

use App\Import\Exception\ImportFailedException;
use App\Import\Exception\InvalidCardDataException;

final readonly class JsonFileReader
{
    /**
     * @return list<array<string, mixed>>
     */
    public function read(string $filePath): array
    {
        $contents = file_get_contents($filePath);
        if ($contents === false) {
            throw new ImportFailedException('Failed to read file: ' . $filePath);
        }

        $data = json_decode($contents, true);

        if (! \is_array($data)) {
            throw new InvalidCardDataException('Failed to load data from source: ' . $filePath);
        }

        /** @var list<array<string, mixed>> $data */
        return $data;
    }
}
