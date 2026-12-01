<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Exception;

final class DailyRecognitionLimitReachedException extends \RuntimeException
{
    public function __construct(
        public readonly \DateTimeImmutable $retryAfter,
    ) {
        parent::__construct('The daily recognition budget is used up');
    }
}
