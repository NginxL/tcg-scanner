<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

/**
 * What a model said: the findId it picked (null when it is not sure) and its short reason.
 */
final readonly class LlmAnswer
{
    public function __construct(
        public ?string $findId,
        public string $reason,
    ) {
    }
}
