<?php

declare(strict_types=1);

namespace App\Tests\User\Collection;

use App\User\Collection\CollectionFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CollectionFilter::class)]
final class CollectionFilterTest extends TestCase
{
    public function testNoInputIsNoFilter(): void
    {
        $filter = CollectionFilter::fromInput([]);

        self::assertFalse($filter->isActive());
        self::assertSame([], $filter->toParameters());
    }

    public function testReadsAllCriteriaAndRoundTripsThemIntoParameters(): void
    {
        $filter = CollectionFilter::fromInput([
            'q' => '  alpha ',
            'game' => '3',
            'set' => '12',
            'rarity' => ' SR ',
            'page' => '2',
        ]);

        self::assertTrue($filter->isActive());
        self::assertSame('alpha', $filter->query);
        self::assertSame(3, $filter->gameId);
        self::assertSame(12, $filter->setId);
        self::assertSame('SR', $filter->rarity);
        self::assertSame([
            'q' => 'alpha',
            'game' => 3,
            'set' => 12,
            'rarity' => 'SR',
        ], $filter->toParameters());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableIdProvider(): iterable
    {
        yield 'text' => ['abc'];
        yield 'negative' => ['-1'];
        yield 'zero' => ['0'];
        yield 'decimal' => ['1.5'];
        yield 'with sql' => ['1; DROP TABLE x'];
        yield 'too long for an id' => ['12345678901234567890'];
        yield 'array' => [['1']];
        yield 'empty' => [''];
        yield 'null' => [null];
    }

    #[DataProvider('unusableIdProvider')]
    public function testUnusableIdsAreIgnored(mixed $value): void
    {
        $filter = CollectionFilter::fromInput([
            'game' => $value,
            'set' => $value,
        ]);

        self::assertNull($filter->gameId);
        self::assertNull($filter->setId);
        self::assertFalse($filter->isActive());
    }

    public function testNonStringTextAndBlankValuesAreIgnored(): void
    {
        $filter = CollectionFilter::fromInput([
            'q' => ['a'],
            'rarity' => '   ',
        ]);

        self::assertSame('', $filter->query);
        self::assertNull($filter->rarity);
    }

    public function testSearchTextIsCutToTheMaximumLength(): void
    {
        $filter = new CollectionFilter(str_repeat('ä', 500));

        self::assertSame(CollectionFilter::MAX_QUERY_LENGTH, mb_strlen($filter->query));
    }
}
