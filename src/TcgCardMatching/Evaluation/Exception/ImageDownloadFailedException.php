<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Exception;

/**
 * The image of a card could not be downloaded: the URL is not https, the request failed or timed out, the file is
 * larger than the limit or it is not a JPEG, PNG or WebP image.
 */
final class ImageDownloadFailedException extends \RuntimeException
{
    public static function fromPrevious(string $message, \Throwable $previous): self
    {
        return new self($message, 0, $previous);
    }
}
