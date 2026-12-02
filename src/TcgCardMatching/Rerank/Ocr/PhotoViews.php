<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr;

/**
 * The views of a photo that are read in turn, cheapest first. The card is somewhere in the frame and its number is
 * small, so after the whole photo come enlarged crops of the lower part (where the number is printed). Measured with
 * generated photos (docs/recognition-evaluation.md): each view reads sizes and tilts the others miss.
 * The crops are made lazily; a photo that is not an image gives no view at all.
 */
final readonly class PhotoViews
{
    /**
     * Wider photos are scaled down first: the text of a card is readable far below that, and Tesseract is slow on big
     * images.
     */
    private const int MAX_WIDTH = 1600;

    /**
     * name => [left, top, right, bottom as shares of the photo, scale, page segmentation mode]
     */
    private const array VIEWS = [
        'whole photo' => [0.0, 0.0, 1.0, 1.0, 1.0, OcrView::SPARSE_TEXT],
        'lower half, enlarged' => [0.0, 0.5, 1.0, 1.0, 2.0, OcrView::SPARSE_TEXT],
        'lower left, enlarged' => [0.0, 0.55, 0.7, 1.0, 3.0, OcrView::SPARSE_TEXT],
        'bottom strip, enlarged' => [0.0, 0.8, 0.8, 1.0, 3.0, OcrView::UNIFORM_BLOCK],
    ];

    /**
     * @return \Generator<int, OcrView>
     */
    public function of(string $jpeg): \Generator
    {
        $photo = $this->decode($jpeg);
        if (! $photo instanceof \GdImage) {
            return;
        }
        foreach (self::VIEWS as $name => [$left, $top, $right, $bottom, $scale, $mode]) {
            $png = $this->png($photo, $left, $top, $right, $bottom, $scale);
            if ($png !== null) {
                yield new OcrView($name, $png, $mode);
            }
        }
    }

    private function decode(string $bytes): ?\GdImage
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            return null;
        }
        if (imagesx($image) > self::MAX_WIDTH) {
            $scaled = imagescale($image, self::MAX_WIDTH, -1, \IMG_BICUBIC);

            return $scaled instanceof \GdImage ? $scaled : null;
        }

        return $image;
    }

    private function png(\GdImage $photo, float $left, float $top, float $right, float $bottom, float $scale): ?string
    {
        $width = imagesx($photo);
        $height = imagesy($photo);
        $crop = imagecrop($photo, [
            'x' => (int) ($left * $width),
            'y' => (int) ($top * $height),
            'width' => max(1, (int) (($right - $left) * $width)),
            'height' => max(1, (int) (($bottom - $top) * $height)),
        ]);
        if (! $crop instanceof \GdImage) {
            return null;
        }
        if ($scale !== 1.0) {
            $crop = imagescale($crop, (int) (imagesx($crop) * $scale), -1, \IMG_BICUBIC);
        }
        if (! $crop instanceof \GdImage) {
            return null;
        }
        imagefilter($crop, \IMG_FILTER_GRAYSCALE);
        ob_start();
        imagepng($crop);

        return (string) ob_get_clean();
    }
}
