<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;

/**
 * The few GD calls the evaluation needs, with the "returns false" results turned into an exception.
 */
final class Gd
{
    public static function create(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        if (! $image instanceof \GdImage) {
            throw new ImageProcessingException('GD could not allocate an image of ' . $width . 'x' . $height . ' pixels.');
        }

        return $image;
    }

    public static function fromBytes(string $bytes): \GdImage
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            throw new ImageProcessingException('The data is not an image GD can read (JPEG, PNG or WebP).');
        }

        return $image;
    }

    /**
     * @param int $quality 0 to 100, values outside are cut to it
     */
    public static function jpeg(\GdImage $image, int $quality): string
    {
        ob_start();
        $written = imagejpeg($image, null, max(0, min(100, $quality)));
        $bytes = (string) ob_get_clean();
        if (! $written || $bytes === '') {
            throw new ImageProcessingException('GD could not encode the JPEG.');
        }

        return $bytes;
    }

    public static function rotate(\GdImage $image, float $degrees, int $background): \GdImage
    {
        $rotated = imagerotate($image, $degrees, $background);
        if (! $rotated instanceof \GdImage) {
            throw new ImageProcessingException('GD could not rotate the image.');
        }

        return $rotated;
    }

    /**
     * A transparent canvas, ready to be drawn on and to be composited onto another image.
     */
    public static function transparent(int $width, int $height): \GdImage
    {
        $image = self::create($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));

        return $image;
    }

    public static function scaled(\GdImage $image, int $width, int $height): \GdImage
    {
        $target = self::create($width, $height);
        imagecopyresampled($target, $image, 0, 0, 0, 0, max(1, $width), max(1, $height), imagesx($image), imagesy($image));

        return $target;
    }
}
