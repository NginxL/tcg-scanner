<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Exception;

final class InvalidMatchSettingsException extends \InvalidArgumentException
{
    public static function outOfRange(string $variable, float|int $value, string $expected): self
    {
        return new self(\sprintf('%s is %s, but must be %s. Fix it in .env.local (see the "Matching" comments in .env).', $variable, $value, $expected));
    }
}
