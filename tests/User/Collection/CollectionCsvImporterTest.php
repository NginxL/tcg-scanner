<?php

declare(strict_types=1);

namespace App\Tests\User\Collection;

use App\Tests\Support\At;
use App\User\Collection\CollectionCsvColumns;
use App\User\Collection\CollectionCsvEntry;
use App\User\Collection\CollectionCsvImporter;
use App\User\Collection\CollectionCsvParser;
use App\User\Collection\CollectionCsvParseResult;
use App\User\Collection\CollectionImportCounts;
use App\User\Collection\CollectionImportEntry;
use App\User\Collection\CollectionImportResult;
use App\User\Collection\SkippedRow;
use App\User\Collection\SkippedRows;
use App\User\Collection\SpreadsheetFormula;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CollectionCsvImporter::class)]
#[UsesClass(CollectionCsvParser::class)]
#[UsesClass(CollectionCsvColumns::class)]
#[UsesClass(CollectionCsvEntry::class)]
#[UsesClass(CollectionCsvParseResult::class)]
#[UsesClass(CollectionImportCounts::class)]
#[UsesClass(CollectionImportEntry::class)]
#[UsesClass(CollectionImportResult::class)]
#[UsesClass(SkippedRow::class)]
#[UsesClass(SkippedRows::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class CollectionCsvImporterTest extends TestCase
{
    public function testWritesKnownCardsAndSkipsUnknownOnes(): void
    {
        $collection = $this->createMock(CollectionEntryRepositoryInterface::class);
        $collection->expects(self::once())->method('findCardIdsByFindIds')
            ->with(['A-1 C', 'X-9 C', 'A-2 R'])
            ->willReturn([
                'A-1 C' => 11,
                'A-2 R' => 12,
            ]);
        $user = new User();
        $collection->expects(self::once())->method('setQuantities')
            ->with(
                $user,
                self::callback(static fn (array $entries): bool => \count($entries) === 2
                    && At::of($entries, 0) instanceof CollectionImportEntry && At::of($entries, 0)->cardId === 11 && At::of($entries, 0)->quantity === 2
                    && At::of($entries, 1) instanceof CollectionImportEntry && At::of($entries, 1)->cardId === 12 && At::of($entries, 1)->quantity === 1),
            )
            ->willReturn(new CollectionImportCounts(1, 1, 0));

        $result = $this->importer($collection)->import($user, $this->file("find_id,quantity\nA-1 C,2\nX-9 C,1\nA-2 R,1\nA-3 R,0\n"));

        self::assertSame(1, $result->counts->created);
        self::assertSame(1, $result->counts->updated);
        self::assertSame(2, $result->skipped->count());
        $reasons = array_map(static fn (SkippedRow $row): string => $row->row . ': ' . $row->reason, $result->skipped->listed());
        self::assertContains('5: quantity is not a whole number from 1 to 1000000', $reasons);
        self::assertContains('3: unknown card', $reasons);
    }

    private function importer(CollectionEntryRepositoryInterface $collection): CollectionCsvImporter
    {
        return new CollectionCsvImporter(new CollectionCsvParser(new MockClock('2026-06-01 12:00:00 UTC')), $collection);
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        \assert(\is_string($path));
        file_put_contents($path, $content);
        register_shutdown_function(static fn (): bool => @unlink($path));

        return $path;
    }
}
