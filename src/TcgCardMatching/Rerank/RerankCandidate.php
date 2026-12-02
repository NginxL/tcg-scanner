<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

/**
 * One candidate as the second opinion sees it.
 */
final readonly class RerankCandidate
{
    public function __construct(
        public string $findId,
        public string $name,
        public ?string $imageUrl,
        public float $score,
    ) {
    }
}
