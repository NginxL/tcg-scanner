<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Exception;

final class VectorizationFailedException extends \RuntimeException
{
    public static function fromPrevious(string $message, \Throwable $previous): self
    {
        return new self($message, 0, $previous);
    }
}
