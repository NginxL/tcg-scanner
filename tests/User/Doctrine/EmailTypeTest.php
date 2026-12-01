<?php

declare(strict_types=1);

namespace App\Tests\User\Doctrine;

use App\User\Doctrine\EmailType;
use App\User\ValueObject\Email;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EmailType::class)]
#[UsesClass(Email::class)]
final class EmailTypeTest extends TestCase
{
    public function testIsNamedEmail(): void
    {
        self::assertSame('email', new EmailType()->getName());
    }

    public function testDatabaseValueBecomesAnEmailObject(): void
    {
        $email = new EmailType()->convertToPHPValue('user@example.com', new PostgreSQLPlatform());

        self::assertInstanceOf(Email::class, $email);
        self::assertSame('user@example.com', $email->value());
    }

    public function testNullEmptyAndNonStringDatabaseValuesBecomeNull(): void
    {
        $type = new EmailType();
        $platform = new PostgreSQLPlatform();

        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertNull($type->convertToPHPValue('', $platform));
        self::assertNull($type->convertToPHPValue(7, $platform));
    }

    public function testEmailObjectIsStoredAsItsValue(): void
    {
        self::assertSame(
            'user@example.com',
            new EmailType()->convertToDatabaseValue(new Email('User@Example.com'), new PostgreSQLPlatform()),
        );
    }

    public function testPlainStringLookupsAreNormalisedLikeStoredAddresses(): void
    {
        self::assertSame(
            'user@example.com',
            new EmailType()->convertToDatabaseValue('  User@Example.COM ', new PostgreSQLPlatform()),
        );
    }

    public function testNullAndUnsupportedValuesAreStoredAsNull(): void
    {
        $type = new EmailType();
        $platform = new PostgreSQLPlatform();

        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToDatabaseValue(42, $platform));
    }
}
