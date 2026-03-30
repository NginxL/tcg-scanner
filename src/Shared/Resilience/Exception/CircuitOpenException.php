<?php

declare(strict_types=1);

namespace App\Shared\Resilience\Exception;

final class CircuitOpenException extends \RuntimeException
{
    public function __construct(string $serviceName)
    {
        parent::__construct(sprintf('Circuit breaker is OPEN for service "%s" — calls are blocked.', $serviceName));
    }
}
