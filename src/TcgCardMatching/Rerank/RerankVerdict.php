<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

/**
 * The answer of a second opinion: the findId it is sure about (one of the candidates), or none.
 */
final readonly class RerankVerdict
{
    public function __construct(
        public ?string $pickedFindId,
        public string $source,
        public string $detail = '',
    ) {
    }

    public static function undecided(string $source, string $detail = ''): self
    {
        return new self(null, $source, $detail);
    }
}
