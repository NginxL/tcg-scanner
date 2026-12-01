<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\ValueObject;

use App\Shared\TcgCard\ValueObject\CardNumber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CardNumber::class)]
final class CardNumberTest extends TestCase
{
    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        $number = new CardNumber("  TS1/001 \n");

        self::assertSame('TS1/001', $number->value());
        self::assertSame('TS1/001', (string) $number);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'tab and newline' => ["\t\n"];
    }

    #[DataProvider('blankProvider')]
    public function testBlankValuesAreRejected(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Card number must not be empty.');

        new CardNumber($value);
    }

    public function testEqualityComparesTheNormalisedValue(): void
    {
        self::assertTrue(new CardNumber('TS1/001')->equals(new CardNumber(' TS1/001 ')));
        self::assertFalse(new CardNumber('TS1/001')->equals(new CardNumber('TS1/002')));
        self::assertFalse(new CardNumber('TS1/001')->equals(new CardNumber('ts1/001')));
    }
}
