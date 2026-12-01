<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

final readonly class ScanResult
{
    public function __construct(
        public string $filename,
    ) {
    }
}
