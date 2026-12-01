<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Reads an element a test expects to exist; the assertion fails with a clear message, and PHPStan knows the offset is
 * there.
 */
final class At
{
    /**
     * @template T
     *
     * @param array<array-key, T> $items
     *
     * @return T
     */
    public static function of(array $items, int|string $key): mixed
    {
        Assert::assertArrayHasKey($key, $items);

        return $items[$key];
    }
}
