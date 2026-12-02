<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Exception\SampleSetException;
use App\User\Collection\SpreadsheetFormula;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * Writes manifest.csv (header "file,find_id") in the format that ManifestReader reads.
 */
final readonly class SampleManifestWriter
{
    public function __construct(
        #[Autowire(service: 'serializer.encoder.csv')]
        private EncoderInterface $encoder,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * @param list<array{file: string, find_id: string}> $rows
     */
    public function write(string $path, array $rows): void
    {
        $escaped = array_map(static fn (array $row): array => [
            'file' => $row['file'],
            'find_id' => SpreadsheetFormula::escape($row['find_id']),
        ], $rows);

        try {
            $this->filesystem->dumpFile($path, $this->encoder->encode($escaped, CsvEncoder::FORMAT, [
                CsvEncoder::END_OF_LINE => "\r\n",
            ]));
        } catch (IOExceptionInterface $e) {
            throw new SampleSetException('Cannot write ' . $path . ': ' . $e->getMessage(), 0, $e);
        }
    }
}
