<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Cap on the photos sent to a vision LLM: one fixed one-day window for the whole instance (limiter "llm_daily", its
 * state lives in PostgreSQL like the one of the recognition budget). A limit below 1 disables the cap.
 */
final readonly class LlmDailyBudget
{
    private const string KEY = 'instance';

    public function __construct(
        #[Autowire(service: 'limiter.llm_daily')]
        private RateLimiterFactoryInterface $limiterFactory,
        #[Autowire('%env(int:LLM_DAILY_LIMIT)%')]
        private int $dailyLimit,
    ) {
    }

    /**
     * Takes one unit; false when the budget of the day is used up.
     */
    public function tryConsume(): bool
    {
        if ($this->dailyLimit < 1) {
            return true;
        }

        return $this->limiterFactory->create(self::KEY)->consume()->isAccepted();
    }
}
