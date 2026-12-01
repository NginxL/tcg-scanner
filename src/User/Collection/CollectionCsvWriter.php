<?php

declare(strict_types=1);

namespace App\User\Collection;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * Turns chunks of collection rows into CSV text (RFC 4180: comma, double quotes, CRLF, UTF-8, header row). Quoting is
 * done by Symfony's CsvEncoder; the chunks are encoded one by one, so memory does not grow with the collection.
 * Format: docs/collection-csv.md.
 */
final readonly class CollectionCsvWriter
{
    /**
     * @var list<string>
     */
    public const array COLUMNS = ['find_id', 'game', 'set', 'card_number', 'name', 'rarity', 'quantity', 'added_at'];

    public const string DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

    public function __construct(
        #[Autowire(service: 'serializer.encoder.csv')]
        private EncoderInterface $encoder,
    ) {
    }

    /**
     * @param iterable<list<CollectionExportRow>> $chunks
     *
     * @return \Generator<int, string>
     */
    public function stream(iterable $chunks): \Generator
    {
        yield $this->encode([array_combine(self::COLUMNS, self::COLUMNS)]);

        foreach ($chunks as $chunk) {
            if ($chunk !== []) {
                yield $this->encode(array_map($this->cells(...), $chunk));
            }
        }
    }

    /**
     * @param list<array<string, string|int>> $rows
     */
    private function encode(array $rows): string
    {
        return $this->encoder->encode($rows, CsvEncoder::FORMAT, [
            CsvEncoder::NO_HEADERS_KEY => true,
            CsvEncoder::END_OF_LINE => "\r\n",
        ]);
    }

    /**
     * @return array<string, string|int>
     */
    private function cells(CollectionExportRow $row): array
    {
        return [
            'find_id' => SpreadsheetFormula::escape($row->findId),
            'game' => SpreadsheetFormula::escape($row->game),
            'set' => SpreadsheetFormula::escape($row->set),
            'card_number' => SpreadsheetFormula::escape($row->cardNumber),
            'name' => SpreadsheetFormula::escape($row->name),
            'rarity' => SpreadsheetFormula::escape($row->rarity),
            'quantity' => $row->quantity,
            'added_at' => $row->addedAt->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT),
        ];
    }
}
