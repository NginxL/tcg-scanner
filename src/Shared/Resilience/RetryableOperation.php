<?php

declare(strict_types=1);

namespace App\Shared\Resilience;

/**
 * Executes a callable with exponential-backoff retry logic.
 *
 * Only retries when the thrown exception is an instance of one of the
 * configured $retryableExceptions classes.  Non-retryable exceptions
 * propagate immediately without consuming retry budget.
 */
final readonly class RetryableOperation
{
    /**
     * @param list<class-string<\Throwable>> $retryableExceptions
     */
    public function __construct(
        private int $maxRetries = 3,
        private int $baseDelayMs = 200,
        private float $multiplier = 2.0,
        private array $retryableExceptions = [\RuntimeException::class],
    ) {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function execute(callable $operation): mixed
    {
        $attempt = 0;
        $delayMs = $this->baseDelayMs;

        while (true) {
            try {
                return $operation();
            } catch (\Throwable $e) {
                if (! $this->isRetryable($e) || $attempt >= $this->maxRetries) {
                    throw $e;
                }

                $attempt++;
                $this->sleep($delayMs);
                $delayMs = (int) ($delayMs * $this->multiplier);
            }
        }
    }

    private function isRetryable(\Throwable $exception): bool
    {
        foreach ($this->retryableExceptions as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function sleep(int $ms): void
    {
        usleep($ms * 1_000);
    }
}
