<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;
use App\TcgCardMatching\Evaluation\ExifOrientation;
use App\TcgCardMatching\Evaluation\Gd;
use App\TcgCardMatching\Evaluation\PhotoPreparer;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PhotoPreparer::class)]
#[UsesClass(Gd::class)]
#[UsesClass(ExifOrientation::class)]
final class PhotoPreparerTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/preparer-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testScalesALargePhotoDownToEightHundredPixelsWideAsJpeg(): void
    {
        $prepared = new PhotoPreparer()->prepare($this->photo('big.png', TestImages::png(1600, 1000)));

        $info = getimagesizefromstring($prepared);
        self::assertIsArray($info);
        self::assertSame(\IMAGETYPE_JPEG, $info[2]);
        self::assertSame([800, 500], [$info[0], $info[1]]);
    }

    public function testScalesASmallPhotoUpToEightHundredPixelsWideLikeTheCanvasOfTheScanPage(): void
    {
        $prepared = new PhotoPreparer()->prepare($this->photo('small.jpg', TestImages::jpeg(400, 560)));

        $info = getimagesizefromstring($prepared);
        self::assertIsArray($info);
        self::assertSame([800, 1120], [$info[0], $info[1]]);
    }

    public function testDataUrlCarriesTheJpeg(): void
    {
        $path = $this->photo('a.png', TestImages::png(100, 100));

        $dataUrl = new PhotoPreparer()->prepareDataUrl($path);

        self::assertStringStartsWith('data:image/jpeg;base64,', $dataUrl);
        self::assertSame(new PhotoPreparer()->prepare($path), base64_decode(substr($dataUrl, \strlen('data:image/jpeg;base64,')), true));
    }

    /**
     * The scan page asks the browser for quality 0.92; libjpeg turns that into the quantisation table of quality 92,
     * whose first (DC) luminance value is 3 (the standard table has 16 there, scaled by (200 - 2 * 92) / 100).
     */
    public function testEncodesWithTheQualityOfTheScanPage(): void
    {
        $prepared = new PhotoPreparer()->prepare($this->photo('a.png', TestImages::png(100, 100)));

        $scale = 200 - 2 * PhotoPreparer::JPEG_QUALITY;
        self::assertSame(intdiv(16 * $scale + 50, 100), $this->firstLuminanceQuantiser($prepared));
        $lowQuality = Gd::jpeg(TestImages::image(100, 100), 50);
        self::assertSame(16, $this->firstLuminanceQuantiser($lowQuality), 'the helper reads the table of a quality 50 image as 16');
    }

    /**
     * The numbers in PHP and in the scan page must stay the same.
     */
    public function testSizeAndQualityAreTheOnesOfTheScanPage(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../assets/scan/frames.js');

        self::assertSame(1, preg_match('/const CAPTURE_WIDTH = (\d+);/', $source, $width));
        self::assertSame(1, preg_match('/const JPEG_QUALITY = (0\.\d+);/', $source, $quality));
        self::assertSame((int) $width[1], PhotoPreparer::WIDTH);
        self::assertSame((int) round((float) $quality[1] * 100), PhotoPreparer::JPEG_QUALITY);
    }

    /**
     * An asymmetric picture (red block in the top left corner, landscape) shows where the corner ends up.
     *
     * @return iterable<string, array{int, bool, array{int, int}}>
     */
    public static function orientations(): iterable
    {
        // [orientation, portrait result, corner where the red block ends up as [right?, bottom?]]
        yield 'upright' => [1, false, [0, 0]];
        yield 'mirrored' => [2, false, [1, 0]];
        yield 'turned by 180 degrees' => [3, false, [1, 1]];
        yield 'flipped vertically' => [4, false, [0, 1]];
        yield 'transposed' => [5, true, [0, 0]];
        yield 'turned 90 degrees clockwise' => [6, true, [1, 0]];
        yield 'transversed' => [7, true, [1, 1]];
        yield 'turned 90 degrees counter-clockwise' => [8, true, [0, 1]];
    }

    /**
     * @param array{int, int} $corner
     */
    #[DataProvider('orientations')]
    public function testAppliesTheExifOrientation(int $orientation, bool $portrait, array $corner): void
    {
        $prepared = new PhotoPreparer()->prepare($this->photo('o.jpg', TestImages::jpeg(400, 200, $orientation)));

        $info = getimagesizefromstring($prepared);
        self::assertIsArray($info);
        self::assertSame($portrait ? [800, 1600] : [800, 400], [$info[0], $info[1]]);
        $x = $corner[0] === 1 ? $info[0] - 10 : 10;
        $y = $corner[1] === 1 ? $info[1] - 10 : 10;
        $pixel = TestImages::pixel($prepared, $x, $y);
        self::assertGreaterThan(200, $pixel[0]);
        self::assertLessThan(80, $pixel[1], 'the red block is in the corner ' . json_encode($corner));
    }

    public function testRejectsAFileThatIsNotAnImage(): void
    {
        $this->expectException(ImageProcessingException::class);

        new PhotoPreparer()->prepare($this->photo('x.jpg', 'not an image'));
    }

    public function testRejectsAFileThatDoesNotExist(): void
    {
        $this->expectException(ImageProcessingException::class);
        $this->expectExceptionMessage('Cannot read nothing.jpg');

        new PhotoPreparer()->prepare($this->directory . '/nothing.jpg');
    }

    private function photo(string $name, string $bytes): string
    {
        file_put_contents($this->directory . '/' . $name, $bytes);

        return $this->directory . '/' . $name;
    }

    /**
     * First value of the first quantisation table (the DC term of the luminance table) of a JPEG.
     */
    private function firstLuminanceQuantiser(string $jpeg): int
    {
        $position = strpos($jpeg, "\xFF\xDB");
        self::assertNotFalse($position);

        return \ord($jpeg[$position + 5]);
    }
}
