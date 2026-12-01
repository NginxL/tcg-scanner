<?php

declare(strict_types=1);

namespace App\Tests\User\Collection;

use App\Tests\Support\At;
use App\User\Collection\CollectionCsvColumns;
use App\User\Collection\CollectionCsvEntry;
use App\User\Collection\CollectionCsvParser;
use App\User\Collection\CollectionCsvParseResult;
use App\User\Collection\Exception\InvalidCollectionCsvException;
use App\User\Collection\SkippedRow;
use App\User\Collection\SkippedRows;
use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CollectionCsvParser::class)]
#[CoversClass(CollectionCsvColumns::class)]
#[CoversClass(SkippedRows::class)]
#[UsesClass(CollectionCsvEntry::class)]
#[UsesClass(CollectionCsvParseResult::class)]
#[UsesClass(SkippedRow::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class CollectionCsvParserTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $files = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testReadsTheColumnsByNameInAnyOrderAndIgnoresOthers(): void
    {
        $result = $this->parse("note,Quantity , FIND_ID,added_at\r\nx,2,A-1 C,2026-03-04T05:06:07Z\r\ny,7,A-2 R,\r\n");

        self::assertCount(2, $result->entries);
        self::assertSame(['A-1 C', 2, '2026-03-04T05:06:07+00:00'], $this->summary(At::of($result->entries, 0)));
        self::assertSame(['A-2 R', 7, null], $this->summary(At::of($result->entries, 1)));
        self::assertSame(0, $result->skipped->count());
    }

    public function testTheOptionalDateColumnMayBeMissing(): void
    {
        $result = $this->parse("find_id,quantity\nA-1 C,1\n");

        self::assertNull(At::of($result->entries, 0)->addedAt);
    }

    public function testAcceptsAByteOrderMarkAndUnixLineEndings(): void
    {
        $result = $this->parse("\xEF\xBB\xBFfind_id,quantity\nA-1 C,4\n");

        self::assertSame(['A-1 C', 4, null], $this->summary(At::of($result->entries, 0)));
    }

    public function testRemovesTheFormulaApostropheAndNothingElse(): void
    {
        $result = $this->parse("find_id,quantity\n'=A-1 C,1\n'Tis C,1\n");

        self::assertSame('=A-1 C', At::of($result->entries, 0)->findId);
        self::assertSame("'Tis C", At::of($result->entries, 1)->findId);
    }

    public function testQuotedCellsMayContainCommasAndLineBreaks(): void
    {
        $result = $this->parse("name,find_id,quantity\n\"a,\nb\",A-1 C,1\n\"x\",A-2 C,x\n");

        self::assertSame('A-1 C', At::of($result->entries, 0)->findId);
        self::assertSame(
            [3],
            array_map(static fn (SkippedRow $row): int => $row->row, $result->skipped->listed()),
            'rows are counted like a spreadsheet does: a record with a line break is one row',
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badRows(): iterable
    {
        yield 'quantity zero' => ["A-1 C,0\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'negative quantity' => ["A-1 C,-2\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'decimal quantity' => ["A-1 C,1.5\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'text quantity' => ["A-1 C,many\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'empty quantity' => ["A-1 C,\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'quantity beyond the limit' => ["A-1 C,1000001\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'huge quantity' => ["A-1 C,99999999999999999999\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'quantity with a formula' => ["A-1 C,=1+1\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'empty key' => [",3\n", 'column find_id is missing or empty'];
        yield 'row too short' => ["A-1 C\n", 'quantity is not a whole number from 1 to 1000000'];
        yield 'row with one empty cell' => ["\"\"\n", 'column find_id is missing or empty'];
    }

    #[DataProvider('badRows')]
    public function testSkipsABadRowAndReportsItsNumber(string $row, string $reason): void
    {
        $result = $this->parse("find_id,quantity\nA-0 C,1\n" . $row . "A-9 C,2\n");

        self::assertSame(['A-0 C', 'A-9 C'], array_map(static fn (CollectionCsvEntry $entry): string => $entry->findId, $result->entries));
        self::assertEquals([new SkippedRow(3, $reason)], $result->skipped->listed());
        self::assertSame(1, $result->skipped->count());
    }

    public function testBlankLinesAreIgnoredButCounted(): void
    {
        $result = $this->parse("find_id,quantity\n\nA-1 C,x\n");

        self::assertSame(3, At::of($result->skipped->listed(), 0)->row);
    }

    public function testACardThatAppearsTwiceKeepsItsFirstRow(): void
    {
        $result = $this->parse("find_id,quantity\nA-1 C,1\nA-1 C,5\n");

        self::assertCount(1, $result->entries);
        self::assertSame(1, At::of($result->entries, 0)->quantity);
        self::assertSame('the card is already in row 2', At::of($result->skipped->listed(), 0)->reason);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function dates(): iterable
    {
        yield 'utc' => ['2026-03-04T05:06:07Z', '2026-03-04T05:06:07+00:00'];
        yield 'offset is converted to utc' => ['2026-03-04T07:06:07+02:00', '2026-03-04T05:06:07+00:00'];
        yield 'without zone it is utc' => ['2026-03-04T05:06:07', '2026-03-04T05:06:07+00:00'];
        yield 'date only' => ['2026-03-04', '2026-03-04T00:00:00+00:00'];
        yield 'garbage' => ['tomorrow', null];
        yield 'impossible day' => ['2026-02-31T00:00:00Z', null];
        yield 'in the future' => ['2999-01-01T00:00:00Z', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('dates')]
    public function testTakesTheDateOnlyWhenItIsValid(string $value, ?string $expected): void
    {
        $result = $this->parse("find_id,quantity,added_at\nA-1 C,1,{$value}\n");

        self::assertCount(1, $result->entries, 'a bad date never skips the row');
        self::assertSame($expected, At::of($result->entries, 0)->addedAt?->format(\DATE_ATOM));
    }

    public function testListsOnlyTheFirstTwentySkippedRowsButCountsAll(): void
    {
        $result = $this->parse("find_id,quantity\n" . str_repeat("A-1 C,x\n", 25));

        self::assertCount(20, $result->skipped->listed());
        self::assertSame(25, $result->skipped->count());
        self::assertSame(2, At::of($result->skipped->listed(), 0)->row);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableFiles(): iterable
    {
        yield 'empty file' => ['', 'The file is empty.'];
        yield 'only a blank line' => ["\n", 'The file is empty.'];
        yield 'no quantity column' => ["find_id,name\nA-1 C,x\n", 'no quantity column'];
        yield 'no key column' => ["name,quantity\nx,1\n", 'no find_id column'];
        yield 'neither column' => ["hello world\n", 'no find_id and no quantity column'];
        yield 'latin-1 text' => ["find_id,quantity\nCaf\xE9 C,1\n", 'not UTF-8 text'];
        yield 'binary' => ["\x89PNG\r\n\x1A\n\0\0\0\rIHDR", 'not UTF-8 text'];
        yield 'nul byte in a text' => ["find_id,quantity\nA-1 C,1\0\n", 'not UTF-8 text'];
    }

    #[DataProvider('unusableFiles')]
    public function testRejectsAFileThatIsNotACollectionExport(string $content, string $message): void
    {
        $this->expectException(InvalidCollectionCsvException::class);
        $this->expectExceptionMessage($message);

        $this->parse($content);
    }

    public function testRejectsAFileOverTheSizeLimitBeforeReadingIt(): void
    {
        $this->expectException(InvalidCollectionCsvException::class);
        $this->expectExceptionMessage('larger than 2 MB');

        $this->parse("find_id,quantity\n" . str_repeat('#', CollectionCsvParser::MAX_BYTES));
    }

    public function testRejectsAFileWithTooManyRows(): void
    {
        $header = "find_id,quantity\n";
        $ok = $this->parse($header . str_repeat("A-1 C,x\n", CollectionCsvParser::MAX_ROWS));
        self::assertSame(CollectionCsvParser::MAX_ROWS, $ok->skipped->count(), 'exactly the limit is fine');

        $this->expectException(InvalidCollectionCsvException::class);
        $this->expectExceptionMessage('more than 20000 rows');

        $this->parse($header . str_repeat("A-1 C,x\n", CollectionCsvParser::MAX_ROWS + 1));
    }

    public function testTheErrorMessagesNeverContainTextFromTheFile(): void
    {
        try {
            $this->parse("<script>alert(1)</script>,secret\nx,y\n");
            self::fail('the header is not usable');
        } catch (InvalidCollectionCsvException $exception) {
            self::assertStringNotContainsString('script', $exception->getMessage());
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /**
     * @return array{string, int, string|null}
     */
    private function summary(CollectionCsvEntry $entry): array
    {
        return [$entry->findId, $entry->quantity, $entry->addedAt?->format(\DATE_ATOM)];
    }

    private function parse(string $content): CollectionCsvParseResult
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        \assert(\is_string($path));
        $this->files[] = $path;
        file_put_contents($path, $content);

        return new CollectionCsvParser(new MockClock('2026-06-01 12:00:00 UTC'))->parse($path);
    }
}
