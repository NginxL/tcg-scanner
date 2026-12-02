<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\ExifOrientation;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExifOrientation::class)]
final class ExifOrientationTest extends TestCase
{
    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function tags(): iterable
    {
        foreach ([1, 3, 6, 8] as $orientation) {
            yield 'little endian ' . $orientation => [$orientation, true];
            yield 'big endian ' . $orientation => [$orientation, false];
        }
    }

    #[DataProvider('tags')]
    public function testReadsTheOrientationTag(int $orientation, bool $littleEndian): void
    {
        self::assertSame($orientation, ExifOrientation::fromJpeg(TestImages::jpeg(40, 20, $orientation, $littleEndian)));
    }

    public function testAJpegWithoutExifIsUpright(): void
    {
        self::assertSame(1, ExifOrientation::fromJpeg(TestImages::jpeg(40, 20)));
    }

    public function testAnOutOfRangeValueIsUpright(): void
    {
        self::assertSame(1, ExifOrientation::fromJpeg(TestImages::jpeg(40, 20, 9)));
    }

    public function testNotAJpegAndBrokenSegmentsAreUpright(): void
    {
        self::assertSame(1, ExifOrientation::fromJpeg(TestImages::png(10, 10)));
        self::assertSame(1, ExifOrientation::fromJpeg(''));
        self::assertSame(1, ExifOrientation::fromJpeg("\xFF\xD8\xFF\xE1\x00\x00garbage"), 'a segment of length zero must not loop forever');
        self::assertSame(1, ExifOrientation::fromJpeg("\xFF\xD8\xFF\xE1\x00\x10Exif\0\0XXXXXXXX"), 'no TIFF header');
        self::assertSame(1, ExifOrientation::fromJpeg(substr(TestImages::jpeg(40, 20, 6), 0, 20)), 'truncated tag directory');
    }
}
