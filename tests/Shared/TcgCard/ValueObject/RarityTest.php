<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\ValueObject;

use App\Shared\TcgCard\ValueObject\Rarity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Rarity::class)]
final class RarityTest extends TestCase
{
    public function testExposesItsValue(): void
    {
        $rarity = new Rarity('RR');

        self::assertSame('RR', $rarity->value());
        self::assertSame('RR', (string) $rarity);
    }

    public function testEmptyRarityIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Rarity must not be empty.');

        new Rarity('');
    }

    public function testEquality(): void
    {
        self::assertTrue(new Rarity('C')->equals(new Rarity('C')));
        self::assertFalse(new Rarity('C')->equals(new Rarity('R')));
    }
}
