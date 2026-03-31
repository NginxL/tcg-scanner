<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Exception;

final class DegradedServiceException extends \RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason);
    }
}
