<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Statistics;

use App\TcgCardMatching\Evaluation\Statistics\ScoreDistribution;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScoreDistribution::class)]
final class ScoreDistributionTest extends TestCase
{
    public function testQuartilesInterpolateBetweenTheClosestRanks(): void
    {
        $distribution = ScoreDistribution::fromValues([0.9, 0.5, 0.7, 0.6, 0.8]);

        self::assertInstanceOf(ScoreDistribution::class, $distribution);
        self::assertSame(5, $distribution->count);
        self::assertEqualsWithDelta(0.5, $distribution->min, 1e-9);
        self::assertEqualsWithDelta(0.6, $distribution->q1, 1e-9);
        self::assertEqualsWithDelta(0.7, $distribution->median, 1e-9);
        self::assertEqualsWithDelta(0.8, $distribution->q3, 1e-9);
        self::assertEqualsWithDelta(0.9, $distribution->max, 1e-9);
    }

    public function testASingleValueIsEveryQuartile(): void
    {
        $distribution = ScoreDistribution::fromValues([0.42]);

        self::assertInstanceOf(ScoreDistribution::class, $distribution);
        self::assertEqualsWithDelta(0.42, $distribution->q1, 1e-9);
        self::assertEqualsWithDelta(0.42, $distribution->median, 1e-9);
        self::assertEqualsWithDelta(0.42, $distribution->q3, 1e-9);
    }

    public function testNoValuesGiveNoDistribution(): void
    {
        self::assertNull(ScoreDistribution::fromValues([]));
    }
}
