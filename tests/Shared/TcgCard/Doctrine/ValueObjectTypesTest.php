<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\Doctrine;

use App\Shared\TcgCard\Doctrine\CardNumberType;
use App\Shared\TcgCard\Doctrine\FindIdType;
use App\Shared\TcgCard\Doctrine\RarityType;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CardNumberType::class)]
#[CoversClass(FindIdType::class)]
#[CoversClass(RarityType::class)]
#[UsesClass(CardNumber::class)]
#[UsesClass(FindId::class)]
#[UsesClass(Rarity::class)]
final class ValueObjectTypesTest extends TestCase
{
    private AbstractPlatform $platform;

    #[\Override]
    protected function setUp(): void
    {
        $this->platform = new PostgreSQLPlatform();
    }

    public function testTypesAreNamedAfterTheirColumnType(): void
    {
        self::assertSame('card_number', new CardNumberType()->getName());
        self::assertSame('find_id', new FindIdType()->getName());
        self::assertSame('rarity', new RarityType()->getName());
    }

    public function testCardNumberRoundTrip(): void
    {
        $type = new CardNumberType();

        $php = $type->convertToPHPValue('TS1/001', $this->platform);
        self::assertInstanceOf(CardNumber::class, $php);
        self::assertSame('TS1/001', $php->value());
        self::assertSame('TS1/001', $type->convertToDatabaseValue($php, $this->platform));
        self::assertSame('TS1/001', $type->convertToDatabaseValue('TS1/001', $this->platform));
    }

    public function testFindIdRoundTrip(): void
    {
        $type = new FindIdType();

        $php = $type->convertToPHPValue('TS1/001 C', $this->platform);
        self::assertInstanceOf(FindId::class, $php);
        self::assertSame('TS1/001 C', $php->value());
        self::assertSame('TS1/001 C', $type->convertToDatabaseValue($php, $this->platform));
        self::assertSame('TS1/001 C', $type->convertToDatabaseValue('TS1/001 C', $this->platform));
    }

    public function testRarityRoundTrip(): void
    {
        $type = new RarityType();

        $php = $type->convertToPHPValue('RR', $this->platform);
        self::assertInstanceOf(Rarity::class, $php);
        self::assertSame('RR', $php->value());
        self::assertSame('RR', $type->convertToDatabaseValue($php, $this->platform));
        self::assertSame('RR', $type->convertToDatabaseValue('RR', $this->platform));
    }

    public function testNullAndEmptyDatabaseValuesBecomeNull(): void
    {
        foreach ([new CardNumberType(), new FindIdType(), new RarityType()] as $type) {
            self::assertNull($type->convertToPHPValue(null, $this->platform), $type::class);
            self::assertNull($type->convertToPHPValue('', $this->platform), $type::class);
            self::assertNull($type->convertToPHPValue(12, $this->platform), $type::class);
            self::assertNull($type->convertToDatabaseValue(null, $this->platform), $type::class);
            self::assertNull($type->convertToDatabaseValue(12, $this->platform), $type::class);
        }
    }
}
