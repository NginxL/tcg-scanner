<?php

declare(strict_types=1);

namespace App\Tests\User\Collection;

use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SpreadsheetFormula::class)]
final class SpreadsheetFormulaTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function escapedValues(): iterable
    {
        yield 'equals sign' => ['=1+1', "'=1+1"];
        yield 'plus' => ['+1', "'+1"];
        yield 'minus' => ['-1', "'-1"];
        yield 'at sign' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'tab' => ["\tx", "'\tx"];
        yield 'carriage return' => ["\rx", "'\rx"];
        yield 'plain text' => ['Sample Card A', 'Sample Card A'];
        yield 'dangerous character inside' => ['a=b', 'a=b'];
        yield 'apostrophe in front of text' => ["'Tis", "'Tis"];
        yield 'apostrophe in front of a formula' => ["'=x", "''=x"];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('escapedValues')]
    public function testEscapeAndUnescape(string $value, string $escaped): void
    {
        self::assertSame($escaped, SpreadsheetFormula::escape($value));
        self::assertSame($value, SpreadsheetFormula::unescape($escaped), 'the round trip is lossless');
    }

    public function testUnescapeLeavesAnOrdinaryApostropheAlone(): void
    {
        self::assertSame("'Tis", SpreadsheetFormula::unescape("'Tis"));
        self::assertSame('=x', SpreadsheetFormula::unescape('=x'), 'only the prefix is removed, a bare formula stays as it is');
    }
}
