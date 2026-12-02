<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Statistics;

/**
 * Minimum, quartiles and maximum of a list of scores; quartiles by linear interpolation between the closest ranks
 * (the usual "type 7" definition of spreadsheets and NumPy).
 */
final readonly class ScoreDistribution
{
    public function __construct(
        public int $count,
        public float $min,
        public float $q1,
        public float $median,
        public float $q3,
        public float $max,
    ) {
    }

    /**
     * @param list<float> $values
     */
    public static function fromValues(array $values): ?self
    {
        if ($values === []) {
            return null;
        }
        sort($values);

        return new self(
            \count($values),
            $values[0],
            self::quantile($values, 0.25),
            self::quantile($values, 0.5),
            self::quantile($values, 0.75),
            $values[\count($values) - 1],
        );
    }

    /**
     * @param non-empty-list<float> $sorted
     */
    private static function quantile(array $sorted, float $fraction): float
    {
        $position = (\count($sorted) - 1) * $fraction;
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        $low = $sorted[$lower] ?? $sorted[0];
        $high = $sorted[$upper] ?? $low;

        return $low + ($high - $low) * ($position - $lower);
    }
}
