<?php

declare(strict_types=1);

namespace App\Tests\User\ValueObject;

use App\User\ValueObject\Email;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Email::class)]
final class EmailTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spellingProvider(): iterable
    {
        yield 'lower case' => ['foo@example.com', 'foo@example.com'];
        yield 'mixed case' => ['Foo@Example.COM', 'foo@example.com'];
        yield 'surrounding whitespace' => ["  foo@example.com\n", 'foo@example.com'];
    }

    #[DataProvider('spellingProvider')]
    public function testAddressIsTrimmedAndLowerCased(string $input, string $expected): void
    {
        $email = new Email($input);

        self::assertSame($expected, $email->value());
        self::assertSame($expected, (string) $email);
    }

    public function testSpellingsOfOneAddressAreEqual(): void
    {
        self::assertTrue(new Email('Foo@Example.com')->equals(new Email('foo@example.com')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'no at sign' => ['not-an-email'];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalidAddressIsRejected(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Email($input);
    }

    public function testNormalizeTrimsAndLowerCasesIncludingNonAsciiLetters(): void
    {
        self::assertSame('äbc@example.com', Email::normalize("  \u{c4}BC@Example.COM \n"));
    }
}
