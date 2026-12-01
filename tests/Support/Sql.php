<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Narrows what DBAL returns (mixed) for the assertions of the database tests.
 */
final class Sql
{
    public static function int(mixed $value): int
    {
        \assert(\is_numeric($value));

        return (int) $value;
    }
}
