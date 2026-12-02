<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * MATCH_LLM_MODELS together with the keys: the models that can be asked at all, in the order they are asked.
 * Entries that are malformed, name an unknown platform or whose platform has no key are dropped. When nothing is left
 * the reranker is switched off; that is logged once per process at warning level.
 */
final class LlmConfiguration
{
    private bool $warned = false;

    public function __construct(
        #[Autowire('%env(MATCH_LLM_MODELS)%')]
        private readonly string $models,
        #[Autowire('%env(OPENROUTER_API_KEY)%')]
        #[\SensitiveParameter]
        private readonly string $openRouterKey,
        #[Autowire('%env(GEMINI_API_KEY)%')]
        #[\SensitiveParameter]
        private readonly string $geminiKey,
        #[Autowire('%env(float:LLM_TIMEOUT)%')]
        private readonly float $timeoutSeconds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<LlmModel>
     */
    public function models(): array
    {
        $usable = [];
        foreach (explode(',', $this->models) as $entry) {
            $model = LlmModel::tryParse($entry);
            if ($model instanceof LlmModel && $this->keyOf($model->platform) !== '') {
                $usable[] = $model;
            }
        }

        if ($usable === [] && ! $this->warned) {
            $this->warned = true;
            $this->logger->warning('The LLM second opinion has no usable model: set MATCH_LLM_MODELS and the key of each platform');
        }

        return $usable;
    }

    /**
     * Overall time limit in seconds: one request takes at most this long, and no further model is asked after it.
     */
    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    /**
     * Removes the keys from a text before it is logged or shown.
     */
    public function redact(string $text): string
    {
        foreach ([$this->openRouterKey, $this->geminiKey] as $key) {
            if ($key !== '') {
                $text = str_replace($key, '***', $text);
            }
        }

        return $text;
    }

    private function keyOf(LlmPlatform $platform): string
    {
        return match ($platform) {
            LlmPlatform::OpenRouter => $this->openRouterKey,
            LlmPlatform::Gemini => $this->geminiKey,
        };
    }
}
