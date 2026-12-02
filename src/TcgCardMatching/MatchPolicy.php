<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the vector search result becomes: which candidates are shown, how many, and when the best one is saved
 * without asking. The values come from the environment (MATCH_*, documented in .env); the defaults here are the
 * same as in .env. A value outside its range fails the construction with a message that names the variable.
 */
final readonly class MatchPolicy
{
    public const float DEFAULT_MIN_SCORE = 0.85;

    public const int DEFAULT_MAX_CANDIDATES = 5;

    public const float DEFAULT_AUTO_SAVE_SCORE = 0.90;

    public const float DEFAULT_AUTO_SAVE_MARGIN = 0.025;

    public const int MAX_CANDIDATES_LIMIT = 20;

    /**
     * MongoDB advises numCandidates of 10 to 20 times the limit (more candidates, better recall, slower query) and
     * allows at most 10 000.
     */
    private const int CANDIDATES_PER_RESULT = 20;

    private const int MAX_NUM_CANDIDATES = 10_000;

    /**
     * Scores are floats from the database: a margin that is exactly at the limit must not fail on rounding.
     */
    private const float MARGIN_TOLERANCE = 1e-9;

    public function __construct(
        #[Autowire('%env(float:MATCH_MIN_SCORE)%')]
        public float $minScore = self::DEFAULT_MIN_SCORE,
        #[Autowire('%env(int:MATCH_MAX_CANDIDATES)%')]
        public int $maxCandidates = self::DEFAULT_MAX_CANDIDATES,
        #[Autowire('%env(float:MATCH_AUTO_SAVE_SCORE)%')]
        public float $autoSaveScore = self::DEFAULT_AUTO_SAVE_SCORE,
        #[Autowire('%env(float:MATCH_AUTO_SAVE_MARGIN)%')]
        public float $autoSaveMargin = self::DEFAULT_AUTO_SAVE_MARGIN,
    ) {
        $this->assertFraction('MATCH_MIN_SCORE', $minScore);
        $this->assertFraction('MATCH_AUTO_SAVE_SCORE', $autoSaveScore);
        $this->assertFraction('MATCH_AUTO_SAVE_MARGIN', $autoSaveMargin);
        if ($maxCandidates < 1 || $maxCandidates > self::MAX_CANDIDATES_LIMIT) {
            throw InvalidMatchSettingsException::outOfRange('MATCH_MAX_CANDIDATES', $maxCandidates, \sprintf('a whole number from 1 to %d', self::MAX_CANDIDATES_LIMIT));
        }
    }

    /**
     * Candidates the vector search considers before it returns the best ones (the $vectorSearch numCandidates).
     */
    public function numCandidates(): int
    {
        return min($this->maxCandidates * self::CANDIDATES_PER_RESULT, self::MAX_NUM_CANDIDATES);
    }

    /**
     * Only scores strictly above the minimum are shown.
     */
    public function isShown(float $score): bool
    {
        return $score > $this->minScore;
    }

    /**
     * Save the best candidate without asking when its score reaches MATCH_AUTO_SAVE_SCORE and it leads the runner-up
     * by at least MATCH_AUTO_SAVE_MARGIN. Without a runner-up there is nothing to confuse it with.
     */
    public function shouldAutoSave(float $topScore, ?float $runnerUpScore): bool
    {
        if ($topScore < $this->autoSaveScore) {
            return false;
        }

        return $runnerUpScore === null || $topScore - $runnerUpScore >= $this->autoSaveMargin - self::MARGIN_TOLERANCE;
    }

    private function assertFraction(string $variable, float $value): void
    {
        if (is_nan($value) || $value < 0.0 || $value > 1.0) {
            throw InvalidMatchSettingsException::outOfRange($variable, $value, 'a number from 0 to 1');
        }
    }
}
