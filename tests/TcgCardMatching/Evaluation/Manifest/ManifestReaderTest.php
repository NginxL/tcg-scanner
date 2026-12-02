<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Manifest;

use App\TcgCardMatching\Evaluation\Manifest\Manifest;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\Manifest\ManifestReader;
use App\TcgCardMatching\Evaluation\Manifest\PhotoInspector;
use App\Tests\Stub\ArrayCardCatalog;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ManifestReader::class)]
#[CoversClass(Manifest::class)]
#[UsesClass(ManifestEntry::class)]
#[UsesClass(PhotoInspector::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class ManifestReaderTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/manifest-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/a.jpg', TestImages::jpeg(64, 48));
        file_put_contents($this->directory . '/b.png', TestImages::png(64, 48));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testReadsFilesAndCardKeysWithSpacesAndSlashes(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,SAMPLE/001 SR\nb.png,\"SAMPLE/002 R\"\n");

        self::assertSame([], $manifest->problems);
        self::assertTrue($manifest->isValid());
        self::assertSame(['a.jpg', 'b.png'], array_map(static fn (ManifestEntry $e): string => $e->file, $manifest->entries));
        self::assertSame(['SAMPLE/001 SR', 'SAMPLE/002 R'], array_map(static fn (ManifestEntry $e): string => $e->findId, $manifest->entries));
        self::assertSame([2, 3], array_map(static fn (ManifestEntry $e): int => $e->line, $manifest->entries));
    }

    public function testAcceptsABomWindowsLineEndingsBlankLinesAndAnyColumnOrder(): void
    {
        $manifest = $this->read("\xEF\xBB\xBFFind_Id,Note,FILE\r\nSAMPLE/001 SR,first,a.jpg\r\n\r\nSAMPLE/002 R,second,b.png\r\n");

        self::assertSame([], $manifest->problems);
        self::assertCount(2, $manifest->entries);
        self::assertSame('a.jpg', At::of($manifest->entries, 0)->file);
        self::assertSame('SAMPLE/001 SR', At::of($manifest->entries, 0)->findId);
        self::assertSame(4, At::of($manifest->entries, 1)->line);
    }

    public function testRemovesTheApostropheOfTheSpreadsheetFormulaGuard(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,'=SAMPLE/004\n");

        self::assertSame([], $manifest->problems);
        self::assertSame('=SAMPLE/004', At::of($manifest->entries, 0)->findId);
    }

    public function testReportsAMissingFile(): void
    {
        $manifest = $this->read("file,find_id\nmissing.jpg,SAMPLE/001 SR\n");

        self::assertFalse($manifest->isValid());
        self::assertSame(['Line 2: the file "missing.jpg" does not exist.'], $manifest->problems);
    }

    public function testReportsAnUnknownCardAndACardWithoutEmbedding(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,SAMPLE/999 X\nb.png,SAMPLE/003 C\n");

        self::assertCount(2, $manifest->problems);
        self::assertStringContainsString('Line 2: the card "SAMPLE/999 X" does not exist', $manifest->problems[0]);
        self::assertStringContainsString('Line 3: the card "SAMPLE/003 C" has no embedding yet', $manifest->problems[1]);
    }

    public function testReportsADuplicateRowEvenWhenTheCardDiffers(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,SAMPLE/001 SR\na.jpg,SAMPLE/001 SR\na.jpg,SAMPLE/002 R\n");

        self::assertSame([
            'Line 3: "a.jpg" is listed again (first on line 2).',
            'Line 4: "a.jpg" is listed again (first on line 2).',
        ], $manifest->problems);
    }

    public function testTwoPhotosOfTheSameCardAreFine(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,SAMPLE/001 SR\nb.png,SAMPLE/001 SR\n");

        self::assertSame([], $manifest->problems);
    }

    public function testReportsAFileThatIsNotAnImage(): void
    {
        file_put_contents($this->directory . '/notes.txt', 'hello');

        $manifest = $this->read("file,find_id\nnotes.txt,SAMPLE/001 SR\n");

        self::assertSame(['Line 2: the file "notes.txt" is not an image file.'], $manifest->problems);
    }

    public function testRefusesAFileOutsideThePhotoFolder(): void
    {
        $outside = sys_get_temp_dir() . '/manifest-outside-' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($outside, TestImages::jpeg(8, 8));

        try {
            $manifest = $this->read("file,find_id\n../" . basename($outside) . ",SAMPLE/001 SR\n");
        } finally {
            unlink($outside);
        }

        self::assertSame(['Line 2: the file "../' . basename($outside) . '" is outside the photo folder.'], $manifest->problems);
    }

    public function testReportsEmptyCells(): void
    {
        $manifest = $this->read("file,find_id\na.jpg,\n,SAMPLE/001 SR\n");

        self::assertSame(['Line 2: both "file" and "find_id" are needed.', 'Line 3: both "file" and "find_id" are needed.'], $manifest->problems);
    }

    public function testRejectsAWrongHeader(): void
    {
        $manifest = $this->read("photo,card\na.jpg,SAMPLE/001 SR\n");

        self::assertFalse($manifest->isValid());
        self::assertSame(['The first line of manifest.csv must be the header "file,find_id".'], $manifest->problems);
    }

    public function testReportsAMissingManifestAndAManifestWithoutRows(): void
    {
        $empty = new ManifestReader($this->catalog(), new PhotoInspector())->read($this->directory);
        self::assertSame(['manifest.csv not found in ' . $this->directory . '.'], $empty->problems);

        $noRows = $this->read("file,find_id\n");
        self::assertSame([], $noRows->problems);
        self::assertFalse($noRows->isValid(), 'a manifest without rows is not usable');
    }

    public function testSortedIsInFileNameOrderAndLimitTakesTheFirstOnes(): void
    {
        $manifest = new Manifest([
            new ManifestEntry('c.jpg', 'X', 4),
            new ManifestEntry('a.jpg', 'X', 2),
            new ManifestEntry('b.jpg', 'X', 3),
        ], []);

        self::assertSame(['a.jpg', 'b.jpg', 'c.jpg'], array_map(static fn (ManifestEntry $e): string => $e->file, $manifest->sorted()));
        self::assertSame(['a.jpg', 'b.jpg'], array_map(static fn (ManifestEntry $e): string => $e->file, $manifest->sorted(2)));
    }

    private function read(string $manifest, ?ArrayCardCatalog $catalog = null): Manifest
    {
        file_put_contents($this->directory . '/manifest.csv', $manifest);

        return new ManifestReader($catalog ?? $this->catalog(), new PhotoInspector())->read($this->directory);
    }

    private function catalog(): ArrayCardCatalog
    {
        return new ArrayCardCatalog([
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 R' => true,
            'SAMPLE/003 C' => false,
            '=SAMPLE/004' => true,
        ]);
    }
}
