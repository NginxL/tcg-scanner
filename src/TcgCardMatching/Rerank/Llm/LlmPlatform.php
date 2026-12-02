<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

/**
 * The providers the second opinion can ask; the value is the prefix used in MATCH_LLM_MODELS.
 */
enum LlmPlatform: string
{
    case OpenRouter = 'openrouter';
    case Gemini = 'gemini';

    /**
     * OpenRouter passes picture URLs on to the model, which fetches them itself. The Gemini API only fetches Google
     * URLs, and this package never downloads pictures, so there the candidates go in by name only.
     */
    public function fetchesImageUrls(): bool
    {
        return $this === self::OpenRouter;
    }
}
