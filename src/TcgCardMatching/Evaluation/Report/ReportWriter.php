<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Report;

use App\TcgCardMatching\Evaluation\Exception\ReportFailedException;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\User\Collection\SpreadsheetFormula;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * Writes one row per photo to a CSV or JSON file (chosen by the extension). The file holds find ids (they contain the
 * card number and can contain more) and stays on the disk of the person who ran the command. Text cells that a
 * spreadsheet would read as a formula get the usual leading apostrophe in the CSV.
 */
final readonly class ReportWriter
{
    /**
     * @var list<string>
     */
    public const array COLUMNS = ['file', 'expected', 'top1', 'top1_score', 'rank_of_expected', 'expected_score', 'top2_score', 'error', 'second_opinion_source', 'second_opinion_pick', 'second_opinion_detail'];

    public function __construct(
        #[Autowire(service: 'serializer.encoder.csv')]
        private EncoderInterface $csvEncoder,
        private Filesystem $filesystem,
    ) {
    }

    public static function supports(string $path): bool
    {
        return \in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), ['csv', 'json'], true);
    }

    /**
     * @param list<PhotoOutcome> $outcomes
     */
    public function write(string $path, array $outcomes): void
    {
        $rows = array_map($this->row(...), $outcomes);
        $encoded = strtolower(pathinfo($path, \PATHINFO_EXTENSION)) === 'csv'
            ? $this->csvEncoder->encode(array_map($this->escaped(...), $rows), CsvEncoder::FORMAT, [
                CsvEncoder::END_OF_LINE => "\r\n",
            ])
            : json_encode($rows, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR) . "\n";

        try {
            $this->filesystem->dumpFile($path, $encoded);
        } catch (IOExceptionInterface $e) {
            throw new ReportFailedException('Cannot write the report: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, string|int|float|null>
     */
    private function row(PhotoOutcome $outcome): array
    {
        return [
            'file' => $outcome->file,
            'expected' => $outcome->expected,
            'top1' => $outcome->top1()?->findId,
            'top1_score' => $outcome->top1()?->score,
            'rank_of_expected' => $outcome->rankOfExpected(),
            'expected_score' => $outcome->expectedScore(),
            'top2_score' => $outcome->top2Score(),
            'error' => $outcome->error,
            'second_opinion_source' => $outcome->secondOpinion?->source,
            'second_opinion_pick' => $outcome->pickedFindId(),
            'second_opinion_detail' => $outcome->secondOpinion?->detail,
        ];
    }

    /**
     * @param array<string, string|int|float|null> $row
     *
     * @return array<string, string|int|float|null>
     */
    private function escaped(array $row): array
    {
        return array_map(static fn (string|int|float|null $cell): string|int|float|null => \is_string($cell) ? SpreadsheetFormula::escape($cell) : $cell, $row);
    }
}
