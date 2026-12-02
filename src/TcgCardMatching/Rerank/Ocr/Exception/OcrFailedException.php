<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr\Exception;

/**
 * The text of a photo could not be read: Tesseract is missing, failed or took too long.
 */
final class OcrFailedException extends \RuntimeException
{
    public static function binaryMissing(string $binary, \Throwable $previous): self
    {
        return new self(\sprintf('Cannot start "%s" (is tesseract-ocr installed?): %s', $binary, $previous->getMessage()), 0, $previous);
    }

    public static function timedOut(float $seconds, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('Tesseract did not finish within %.1f s', $seconds), 0, $previous);
    }

    public static function exited(int $code, string $errorOutput): self
    {
        return new self(\sprintf('Tesseract exited with code %d: %s', $code, mb_substr(trim($errorOutput), 0, 200)));
    }
}
