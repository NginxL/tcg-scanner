<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

/**
 * One entry of MATCH_LLM_MODELS: "<platform>:<model>", the model name may itself contain colons (":free").
 */
final readonly class LlmModel
{
    /**
     * @param non-empty-string $name
     */
    public function __construct(
        public LlmPlatform $platform,
        public string $name,
    ) {
    }

    public static function tryParse(string $entry): ?self
    {
        $parts = explode(':', trim($entry), 2);
        $platform = LlmPlatform::tryFrom($parts[0]);
        $name = trim($parts[1] ?? '');
        if (! $platform instanceof LlmPlatform || $name === '') {
            return null;
        }

        return new self($platform, $name);
    }

    public function label(): string
    {
        return $this->platform->value . ':' . $this->name;
    }
}
