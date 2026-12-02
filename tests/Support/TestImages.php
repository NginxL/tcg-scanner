<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Draws the pictures the evaluation tests need (no card artwork): a plain image with one coloured corner block, so
 * that a turned or flipped picture can be told apart.
 */
final class TestImages
{
    public static function image(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        \assert($image instanceof \GdImage);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 240, 240, 240));
        imagefilledrectangle($image, 0, 0, intdiv($width, 4), intdiv($height, 4), (int) imagecolorallocate($image, 255, 0, 0));

        return $image;
    }

    public static function png(int $width, int $height): string
    {
        ob_start();
        imagepng(self::image($width, $height));

        return (string) ob_get_clean();
    }

    /**
     * A JPEG whose red marker is in the top left corner, with an EXIF orientation tag (none for null).
     */
    public static function jpeg(int $width, int $height, ?int $orientation = null, bool $littleEndian = true): string
    {
        ob_start();
        imagejpeg(self::image($width, $height), null, 95);
        $jpeg = (string) ob_get_clean();

        return $orientation === null ? $jpeg : substr($jpeg, 0, 2) . self::exifSegment($orientation, $littleEndian) . substr($jpeg, 2);
    }

    public static function exifSegment(int $orientation, bool $littleEndian): string
    {
        $short = $littleEndian ? 'v' : 'n';
        $long = $littleEndian ? 'V' : 'N';
        $tiff = ($littleEndian ? 'II' : 'MM') . pack($short, 42) . pack($long, 8)
            . pack($short, 1) . pack($short, 0x0112) . pack($short, 3) . pack($long, 1) . pack($short, $orientation) . "\0\0"
            . pack($long, 0);
        $payload = "Exif\0\0" . $tiff;

        return "\xFF\xE1" . pack('n', \strlen($payload) + 2) . $payload;
    }

    /**
     * Colour of the pixel (x, y) of an encoded image as [red, green, blue].
     *
     * @return array{int, int, int}
     */
    public static function pixel(string $bytes, int $x, int $y): array
    {
        $image = imagecreatefromstring($bytes);
        \assert($image instanceof \GdImage);
        $rgb = imagecolorat($image, $x, $y);
        \assert(\is_int($rgb));

        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    }
}
