<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\ValueObject;

use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindId::class)]
#[UsesClass(CardNumber::class)]
#[UsesClass(Rarity::class)]
final class FindIdTest extends TestCase
{
    public function testExposesItsValue(): void
    {
        $findId = new FindId('TS1/001 C');

        self::assertSame('TS1/001 C', $findId->value());
        self::assertSame('TS1/001 C', (string) $findId);
    }

    public function testEmptyFindIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('FindId must not be empty.');

        new FindId('');
    }

    public function testIsBuiltFromCardNumberAndRarityWithASingleSpace(): void
    {
        $findId = FindId::fromCardNumberAndRarity(new CardNumber('TS1/001'), new Rarity('RR'));

        self::assertSame('TS1/001 RR', $findId->value());
    }

    public function testEquality(): void
    {
        self::assertTrue(new FindId('TS1/001 C')->equals(new FindId('TS1/001 C')));
        self::assertFalse(new FindId('TS1/001 C')->equals(new FindId('TS1/001 R')));
    }
}
