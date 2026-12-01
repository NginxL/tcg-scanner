<?php

declare(strict_types=1);

namespace App\Tests\User\Collection;

use App\Tests\Support\At;
use App\User\Collection\CollectionCsvWriter;
use App\User\Collection\CollectionExportRow;
use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

#[CoversClass(CollectionCsvWriter::class)]
#[UsesClass(CollectionExportRow::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class CollectionCsvWriterTest extends TestCase
{
    public function testWritesTheHeaderRowAlone(): void
    {
        self::assertSame(
            "find_id,game,set,card_number,name,rarity,quantity,added_at\r\n",
            $this->write([]),
        );
    }

    public function testWritesOneLineForEachRowAcrossChunks(): void
    {
        $csv = $this->write([
            [$this->row('A-1 C', 'Sample Card A'), $this->row('A-2 R', 'Sample Card B', 3)],
            [],
            [$this->row('A-3 R', 'Sample Card C')],
        ]);

        self::assertSame(
            "find_id,game,set,card_number,name,rarity,quantity,added_at\r\n"
            . "\"A-1 C\",\"Sample Game\",\"Sample Set\",A-1,\"Sample Card A\",C,1,2026-03-04T05:06:07Z\r\n"
            . "\"A-2 R\",\"Sample Game\",\"Sample Set\",A-2,\"Sample Card B\",R,3,2026-03-04T05:06:07Z\r\n"
            . "\"A-3 R\",\"Sample Game\",\"Sample Set\",A-3,\"Sample Card C\",R,1,2026-03-04T05:06:07Z\r\n",
            $csv,
        );
    }

    public function testQuotesCommasQuotesAndLineBreaksLikeRfc4180(): void
    {
        $csv = $this->write([[$this->row('A-1 C', "Sample, \"Quoted\"\nCard")]]);

        self::assertStringContainsString(',"Sample, ""Quoted""' . "\n" . 'Card",', $csv);
        $records = $this->read($csv);
        self::assertSame("Sample, \"Quoted\"\nCard", At::of(At::of($records, 1), 4));
    }

    public function testWritesCellsThatLookLikeFormulasWithAnApostrophe(): void
    {
        $csv = $this->write([[$this->row('A-1 C', '=HYPERLINK("http://example.com")')]]);

        $records = $this->read($csv);
        self::assertSame('\'=HYPERLINK("http://example.com")', At::of(At::of($records, 1), 4));
        foreach (['+x', '-x', '@x', "\tx", "\rx"] as $text) {
            $records = $this->read($this->write([[$this->row('A-1 C', $text)]]));
            self::assertSame("'" . $text, At::of(At::of($records, 1), 4));
        }
    }

    public function testWritesTheDateInUtc(): void
    {
        $row = new CollectionExportRow('A-1 C', 'G', 'S', 'A-1', 'N', 'C', 1, new \DateTimeImmutable('2026-03-04 07:06:07', new \DateTimeZone('Europe/Berlin')));

        self::assertStringContainsString(',2026-03-04T06:06:07Z' . "\r\n", $this->write([[$row]]));
    }

    public function testStreamsOneChunkAtATime(): void
    {
        /** @var \ArrayObject<int, int> $produced */
        $produced = new \ArrayObject();
        $chunks = (function () use ($produced): \Generator {
            for ($i = 1; $i <= 3; ++$i) {
                $produced[] = $i;
                yield [$this->row('A-' . $i . ' C', 'Sample Card')];
            }
        })();

        $stream = new CollectionCsvWriter(new CsvEncoder())->stream($chunks);
        $stream->current(); // header
        self::assertCount(0, $produced, 'nothing is read before the header is out');
        $stream->next();
        self::assertCount(1, $produced);
        $stream->next();
        self::assertCount(2, $produced, 'the next chunk is read only when it is needed');
    }

    /**
     * @param list<list<CollectionExportRow>> $chunks
     */
    private function write(array $chunks): string
    {
        return implode('', iterator_to_array(new CollectionCsvWriter(new CsvEncoder())->stream($chunks), false));
    }

    /**
     * @return list<list<string|null>>
     */
    private function read(string $csv): array
    {
        $handle = fopen('php://memory', 'r+');
        \assert(\is_resource($handle));
        fwrite($handle, $csv);
        rewind($handle);
        $records = [];
        while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $records[] = $record;
        }
        fclose($handle);

        return $records;
    }

    private function row(string $findId, string $name, int $quantity = 1): CollectionExportRow
    {
        $parts = explode(' ', $findId, 2);

        return new CollectionExportRow(
            $findId,
            'Sample Game',
            'Sample Set',
            At::of($parts, 0),
            $name,
            At::of($parts, 1),
            $quantity,
            new \DateTimeImmutable('2026-03-04 05:06:07', new \DateTimeZone('UTC')),
        );
    }
}
