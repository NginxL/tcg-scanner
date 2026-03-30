<?php

declare(strict_types=1);

namespace App\Shared\Resilience;

use App\Shared\Resilience\Exception\CircuitOpenException;

/**
 * Simple APCu-backed circuit breaker (falls back to in-memory array when APCu is unavailable).
 *
 * States:
 *   CLOSED    — normal operation; failures are counted.
 *   OPEN      — calls are blocked; after $resetTimeout seconds a probe is allowed (HALF_OPEN).
 *   HALF_OPEN — one probe call is allowed; success resets to CLOSED, failure stays OPEN.
 */
final class CircuitBreaker
{
    private const string STATE_CLOSED = 'CLOSED';

    private const string STATE_OPEN = 'OPEN';

    private const string STATE_HALF_OPEN = 'HALF_OPEN';

    /**
     * @var array<string, mixed> In-memory fallback storage when APCu is unavailable.
     */
    private static array $memory = [];

    public function __construct(
        private readonly string $serviceName,
        private readonly int $failureThreshold = 5,
        private readonly int $resetTimeout = 60,
    ) {
    }

    /**
     * @template T
     * @param callable(): T          $operation
     * @param (callable(): T)|null   $fallback
     * @return T
     */
    public function call(callable $operation, ?callable $fallback = null): mixed
    {
        $state = $this->getState();

        if ($state === self::STATE_OPEN) {
            $openedAt = $this->read('opened_at', 0);
            \assert(\is_int($openedAt));

            if ((time() - $openedAt) >= $this->resetTimeout) {
                $this->setState(self::STATE_HALF_OPEN);
            } else {
                return $this->handleOpen($fallback);
            }
        }

        try {
            $result = $operation();
            $this->onSuccess();
            return $result;
        } catch (\Throwable $e) {
            $this->onFailure();
            throw $e;
        }
    }

    private function onSuccess(): void
    {
        $this->write('failures', 0);
        $this->setState(self::STATE_CLOSED);
    }

    private function onFailure(): void
    {
        $failures = $this->read('failures', 0);
        \assert(\is_int($failures));
        $failures++;
        $this->write('failures', $failures);

        if ($failures >= $this->failureThreshold || $this->getState() === self::STATE_HALF_OPEN) {
            $this->setState(self::STATE_OPEN);
            $this->write('opened_at', time());
        }
    }

    private function handleOpen(?callable $fallback): mixed
    {
        if ($fallback !== null) {
            return $fallback();
        }

        throw new CircuitOpenException($this->serviceName);
    }

    private function getState(): string
    {
        $state = $this->read('state', self::STATE_CLOSED);
        \assert(\is_string($state));
        return $state;
    }

    private function setState(string $state): void
    {
        $this->write('state', $state);
    }

    private function key(string $field): string
    {
        return sprintf('circuit_breaker.%s.%s', $this->serviceName, $field);
    }

    private function read(string $field, mixed $default): mixed
    {
        if (\extension_loaded('apcu') && \apcu_enabled()) {
            $value = \apcu_fetch($this->key($field), $success);
            return $success ? $value : $default;
        }

        return self::$memory[$this->key($field)] ?? $default;
    }

    private function write(string $field, mixed $value): void
    {
        if (\extension_loaded('apcu') && \apcu_enabled()) {
            \apcu_store($this->key($field), $value);
            return;
        }

        self::$memory[$this->key($field)] = $value;
    }
}
