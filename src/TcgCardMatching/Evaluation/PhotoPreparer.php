<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;

/**
 * Prepares a photo the way the scan page does before it posts it to /api/match: the image is drawn at 800 px width
 * (height in proportion) and encoded as JPEG with quality 0.92 (assets/scan/frames.js: CAPTURE_WIDTH, JPEG_QUALITY;
 * a test compares the numbers). The browser encoder and GD's libjpeg differ in the last bits, not in size or quality.
 * An EXIF orientation is applied first, because the browser's video frame is always upright.
 */
final class PhotoPreparer
{
    public const int WIDTH = 800;

    public const int JPEG_QUALITY = 92;

    /**
     * @return string the JPEG bytes
     */
    public function prepare(string $path): string
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new ImageProcessingException(\sprintf('Cannot read %s.', basename($path)));
        }
        $image = $this->oriented(Gd::fromBytes($bytes), ExifOrientation::fromJpeg($bytes));
        $height = max(1, (int) round(self::WIDTH * imagesy($image) / imagesx($image)));

        return Gd::jpeg(Gd::scaled($image, self::WIDTH, $height), self::JPEG_QUALITY);
    }

    public function prepareDataUrl(string $path): string
    {
        return $this->dataUrl($this->prepare($path));
    }

    public function dataUrl(string $jpeg): string
    {
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    private function oriented(\GdImage $image, int $orientation): \GdImage
    {
        return match ($orientation) {
            2 => $this->flipped($image, \IMG_FLIP_HORIZONTAL),
            3 => Gd::rotate($image, 180, 0),
            4 => $this->flipped($image, \IMG_FLIP_VERTICAL),
            5 => $this->flipped(Gd::rotate($image, 90, 0), \IMG_FLIP_VERTICAL),
            6 => Gd::rotate($image, -90, 0),
            7 => $this->flipped(Gd::rotate($image, -90, 0), \IMG_FLIP_VERTICAL),
            8 => Gd::rotate($image, 90, 0),
            default => $image,
        };
    }

    private function flipped(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }
}
