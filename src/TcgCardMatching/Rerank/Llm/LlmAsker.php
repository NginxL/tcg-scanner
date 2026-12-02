<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\RerankCandidate;
use Psr\Container\ContainerInterface;
use Symfony\AI\Platform\Bridge\Gemini\Gemini;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Asks one model one question. Throws whatever the platform throws (rate limit, server error, timeout) and
 * UnusableLlmAnswerException; the caller decides what to do with it.
 */
final readonly class LlmAsker
{
    public function __construct(
        #[AutowireLocator(services: [
            'openrouter' => new Autowire(service: 'ai.platform.openrouter'),
            'gemini' => new Autowire(service: 'ai.platform.gemini'),
        ])]
        private ContainerInterface $platforms,
        private LlmPromptBuilder $promptBuilder,
        private LlmAnswerParser $answerParser,
        private LlmImageUrlSupport $imageUrlSupport,
    ) {
    }

    /**
     * @param list<RerankCandidate> $candidates
     */
    public function ask(LlmModel $model, string $jpeg, array $candidates): LlmAnswer
    {
        $platform = $this->platforms->get($model->platform->value);
        \assert($platform instanceof PlatformInterface);

        $withUrls = $this->imageUrlSupport->accepts($model);
        try {
            $text = $this->invoke($platform, $model, $jpeg, $candidates, $withUrls);
        } catch (\Throwable $e) {
            if (! $withUrls || ! LlmImageUrlSupport::isRefusal($e->getMessage())) {
                throw $e;
            }

            // The endpoint takes no picture URLs: remember that and ask the same model again by name only.
            $this->imageUrlSupport->markRefused($model);
            $text = $this->invoke($platform, $model, $jpeg, $candidates, false);
        }

        return $this->answerParser->parse($text, $candidates);
    }

    /**
     * @param list<RerankCandidate> $candidates
     */
    private function invoke(PlatformInterface $platform, LlmModel $model, string $jpeg, array $candidates, bool $withUrls): string
    {
        $messages = $this->promptBuilder->build($jpeg, $candidates, $model->platform, $withUrls);

        return $platform->invoke($this->definition($model), $messages)->asText();
    }

    /**
     * The model is defined here instead of looked up in the bridge's catalog: the free models change every few days
     * and a stale catalog would refuse a model that exists.
     */
    private function definition(LlmModel $model): Model
    {
        $capabilities = [Capability::INPUT_MESSAGES, Capability::INPUT_TEXT, Capability::INPUT_IMAGE, Capability::OUTPUT_TEXT];

        return match ($model->platform) {
            LlmPlatform::OpenRouter => new CompletionsModel($model->name, $capabilities),
            LlmPlatform::Gemini => new Gemini($model->name, $capabilities),
        };
    }
}
