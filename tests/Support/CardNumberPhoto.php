<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Draws a photo for the card number reader (no card artwork): a card-like rectangle on a darker table with a made-up
 * name in the middle and the card number printed at the bottom left, in a font of the image, at a chosen text height
 * and a slight rotation.
 */
final class CardNumberPhoto
{
    private const string FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    /**
     * @param int $textHeight height of the number's capital letters in pixels of the finished photo
     * @param float $rotation degrees, counter-clockwise
     */
    public static function jpeg(string $text, int $textHeight, float $rotation = 0.0, int $width = 800, int $height = 1000): string
    {
        $image = self::draw($text, $textHeight, $width, $height);
        if ($rotation !== 0.0) {
            $table = (int) imagecolorallocate($image, 60, 64, 70);
            $rotated = imagerotate($image, $rotation, $table);
            \assert($rotated instanceof \GdImage);
            $image = $rotated;
        }

        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    public static function fontAvailable(): bool
    {
        return is_file(self::FONT) && \function_exists('imagettftext');
    }

    private static function draw(string $text, int $textHeight, int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        \assert($image instanceof \GdImage);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 60, 64, 70));

        $left = intdiv($width, 10);
        $top = intdiv($height, 20);
        $right = $width - $left;
        $bottom = $height - $top;
        imagefilledrectangle($image, $left, $top, $right, $bottom, (int) imagecolorallocate($image, 238, 226, 196));
        imagerectangle($image, $left + 12, $top + 12, $right - 12, $bottom - 12, (int) imagecolorallocate($image, 90, 60, 40));
        imagefilledrectangle($image, $left + 30, $top + 60, $right - 30, intdiv($height * 11, 20), (int) imagecolorallocate($image, 120, 150, 190));

        $ink = (int) imagecolorallocate($image, 20, 20, 20);
        self::write($image, 'Sample Card A', 30, $left + 40, intdiv($height * 12, 20), $ink);
        self::write($image, 'A made-up effect text for the test photo', 12, $left + 40, intdiv($height * 13, 20), $ink);
        self::write($image, $text, $textHeight, $left + 30, $bottom - 30, $ink);

        return $image;
    }

    private static function write(\GdImage $image, string $text, int $capitalHeight, int $x, int $baseline, int $colour): void
    {
        imagettftext($image, self::fontSize($capitalHeight), 0, $x, $baseline, $colour, self::FONT, $text);
    }

    /**
     * The font size (GD takes points) whose capital letters are $capitalHeight pixels high, measured on an "H".
     */
    private static function fontSize(int $capitalHeight): float
    {
        $probe = 100.0;
        $box = imagettfbbox($probe, 0, self::FONT, 'H');
        \assert(\is_array($box));
        $bottom = $box[1] ?? null;
        $top = $box[5] ?? null;
        \assert(\is_int($bottom) && \is_int($top));
        $measured = abs($bottom - $top);

        return max(1.0, $probe * $capitalHeight / max(1, $measured));
    }
}
