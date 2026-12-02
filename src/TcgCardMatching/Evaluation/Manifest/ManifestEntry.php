<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Manifest;

final readonly class ManifestEntry
{
    public function __construct(
        public string $file,
        public string $findId,
        public int $line,
    ) {
    }
}
