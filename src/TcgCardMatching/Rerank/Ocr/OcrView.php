<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr;

/**
 * One way of looking at the photo for Tesseract: an image (PNG bytes) and the page segmentation mode to read it with.
 */
final readonly class OcrView
{
    public const int SPARSE_TEXT = 11;

    public const int UNIFORM_BLOCK = 6;

    public function __construct(
        public string $name,
        public string $png,
        public int $pageSegmentationMode = self::SPARSE_TEXT,
    ) {
    }
}
