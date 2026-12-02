<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Report;

use App\TcgCardMatching\Evaluation\Exception\ReportFailedException;
use App\TcgCardMatching\Evaluation\Report\ReportWriter;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Support\At;
use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

#[CoversClass(ReportWriter::class)]
#[UsesClass(PhotoOutcome::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class ReportWriterTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/report-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testWritesOneCsvRowPerPhoto(): void
    {
        $path = $this->directory . '/nested/report.csv';

        $this->writer()->write($path, $this->outcomes());

        $lines = explode("\r\n", rtrim((string) file_get_contents($path), "\r\n"));
        self::assertSame('file,expected,top1,top1_score,rank_of_expected,expected_score,top2_score,error,second_opinion_source,second_opinion_pick,second_opinion_detail', $lines[0]);
        self::assertCount(5, $lines, 'header and four rows');
        self::assertSame('p1.jpg,"SAMPLE/001 SR","SAMPLE/001 SR",0.95,1,0.95,0.8,,,,', $lines[1]);
        self::assertSame('p3.jpg,"SAMPLE/001 SR","SAMPLE/002 R",0.9,,,,,,,', $lines[3]);
        self::assertSame('p4.jpg,"SAMPLE/001 SR",,,,,,"The recognition service is unavailable",,,', $lines[4]);
    }

    public function testGuardsCellsThatASpreadsheetWouldReadAsAFormula(): void
    {
        $path = $this->directory . '/report.csv';

        $this->writer()->write($path, $this->outcomes());

        $content = (string) file_get_contents($path);
        self::assertStringContainsString("'=SAMPLE/003", $content);
        self::assertStringNotContainsString(',=SAMPLE/003', $content);
    }

    public function testWritesJsonWithTheSameColumns(): void
    {
        $path = $this->directory . '/report.json';

        $this->writer()->write($path, $this->outcomes());

        $rows = $this->rows($path);
        self::assertCount(4, $rows);
        self::assertSame(ReportWriter::COLUMNS, array_keys(At::of($rows, 0)));
        self::assertSame([
            'file' => 'p2.jpg',
            'expected' => '=SAMPLE/003',
            'top1' => 'SAMPLE/002 R',
            'top1_score' => 0.9,
            'rank_of_expected' => 2,
            'expected_score' => 0.85,
            'top2_score' => 0.85,
            'error' => null,
            'second_opinion_source' => null,
            'second_opinion_pick' => null,
            'second_opinion_detail' => null,
        ], At::of($rows, 1));
        self::assertNull(At::of(At::of($rows, 3), 'top1'));
        self::assertSame('The recognition service is unavailable', At::of(At::of($rows, 3), 'error'));
    }

    public function testTheRowOfAPhotoThatGotASecondOpinionNamesItsSourcePickAndDetail(): void
    {
        $path = $this->directory . '/report.json';
        $outcome = new PhotoOutcome('p1.jpg', 'SAMPLE/001 SR', [new ScoredCard('SAMPLE/002 R', 0.9), new ScoredCard('SAMPLE/001 SR', 0.88)], null, new RerankVerdict('SAMPLE/001 SR', 'ocr', 'number read in: whole photo'));

        $this->writer()->write($path, [$outcome]);

        $row = At::of($this->rows($path), 0);
        self::assertSame('ocr', At::of($row, 'second_opinion_source'));
        self::assertSame('SAMPLE/001 SR', At::of($row, 'second_opinion_pick'));
        self::assertSame('number read in: whole photo', At::of($row, 'second_opinion_detail'));
    }

    public function testSupportsCsvAndJsonByTheExtension(): void
    {
        self::assertTrue(ReportWriter::supports('a/report.csv'));
        self::assertTrue(ReportWriter::supports('REPORT.JSON'));
        self::assertFalse(ReportWriter::supports('report.txt'));
        self::assertFalse(ReportWriter::supports('report'));
    }

    public function testReportsAnUnwritableTarget(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/file', 'x');

        $this->expectException(ReportFailedException::class);

        $this->writer()->write($this->directory . '/file/report.csv', $this->outcomes());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $rows = [];
        foreach ($decoded as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return list<PhotoOutcome>
     */
    private function outcomes(): array
    {
        return [
            new PhotoOutcome('p1.jpg', 'SAMPLE/001 SR', [new ScoredCard('SAMPLE/001 SR', 0.95), new ScoredCard('SAMPLE/002 R', 0.8)]),
            new PhotoOutcome('p2.jpg', '=SAMPLE/003', [new ScoredCard('SAMPLE/002 R', 0.9), new ScoredCard('=SAMPLE/003', 0.85)]),
            new PhotoOutcome('p3.jpg', 'SAMPLE/001 SR', [new ScoredCard('SAMPLE/002 R', 0.9)]),
            new PhotoOutcome('p4.jpg', 'SAMPLE/001 SR', [], 'The recognition service is unavailable'),
        ];
    }

    private function writer(): ReportWriter
    {
        return new ReportWriter(new CsvEncoder(), new Filesystem());
    }
}
