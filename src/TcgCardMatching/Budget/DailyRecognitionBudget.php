<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Budget;

use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One fixed one-day window shared by the whole instance (limiter "voyage_daily"); a limit below 1 disables the cap.
 * The window starts with the first call and its state lives in PostgreSQL, see config/packages/rate_limiter.yaml.
 */
#[WhenNot('demo')]
final readonly class DailyRecognitionBudget implements RecognitionBudgetInterface
{
    private const string KEY = 'instance';

    public function __construct(
        #[Autowire(service: 'limiter.voyage_daily')]
        private RateLimiterFactoryInterface $limiterFactory,
        #[Autowire('%env(int:VOYAGE_DAILY_LIMIT)%')]
        private int $dailyLimit,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function consume(): void
    {
        if ($this->dailyLimit < 1) {
            return;
        }

        $rateLimit = $this->limiterFactory->create(self::KEY)->consume();
        if ($rateLimit->isAccepted()) {
            return;
        }

        $this->logger->warning('The daily recognition budget is used up, scans are refused', [
            'limit' => $this->dailyLimit,
            'retryAfter' => $rateLimit->getRetryAfter()->format(\DATE_ATOM),
        ]);

        throw new DailyRecognitionLimitReachedException($rateLimit->getRetryAfter());
    }
}
