<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\RateLimitExceededException;

/**
 * Second opinion from a vision LLM. The models of MATCH_LLM_MODELS are asked one after the other until one gives a
 * usable answer: a model that is rate limited (429) is skipped for the cool-down (until midnight UTC when the daily free quota is used
 * up), one that fails otherwise (5xx,
 * timeout, garbage) is only skipped for this photo. Never throws: every failure is an undecided verdict.
 */
final readonly class LlmReranker implements CandidateRerankerInterface
{
    private const string SOURCE = 'llm';

    public function __construct(
        private LlmConfiguration $configuration,
        private LlmCooldown $cooldown,
        private LlmAsker $asker,
        private LlmDailyBudget $budget,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function rerank(string $jpeg, array $candidates): RerankVerdict
    {
        $models = array_values(array_filter(
            $this->configuration->models(),
            fn (LlmModel $model): bool => ! $this->cooldown->isCoolingDown($model),
        ));
        if ($models === [] || $candidates === []) {
            return RerankVerdict::undecided(self::SOURCE, 'no model to ask (none configured, no key, or all cooling down)');
        }

        if (! $this->budget->tryConsume()) {
            $this->logger->warning('The daily limit of LLM second opinions is used up (LLM_DAILY_LIMIT)');

            return RerankVerdict::undecided(self::SOURCE, 'daily limit reached');
        }

        return $this->askInTurn($models, $jpeg, $candidates);
    }

    /**
     * @param list<LlmModel>        $models
     * @param list<RerankCandidate> $candidates
     */
    private function askInTurn(array $models, string $jpeg, array $candidates): RerankVerdict
    {
        $started = microtime(true);
        foreach ($models as $position => $model) {
            if ($position > 0 && $this->isOutOfTime($started)) {
                break;
            }

            try {
                $answer = $this->asker->ask($model, $jpeg, $candidates);
            } catch (\Throwable $e) {
                $this->handleFailure($model, $e);

                continue;
            }

            return new RerankVerdict($answer->findId, self::SOURCE . ':' . $model->label(), $answer->reason);
        }

        return RerankVerdict::undecided(self::SOURCE, 'no model gave a usable answer');
    }

    private function isOutOfTime(float $started): bool
    {
        return microtime(true) - $started >= $this->configuration->timeoutSeconds();
    }

    private function handleFailure(LlmModel $model, \Throwable $e): void
    {
        if ($e instanceof RateLimitExceededException) {
            if (LlmCooldown::isDailyQuota($e->getMessage())) {
                $this->cooldown->coolDownUntilMidnight($model);
            } else {
                $this->cooldown->coolDown($model);
            }
        }

        $this->logger->warning('A model of the LLM second opinion failed, the next one is asked', [
            'model' => $model->label(),
            'error' => $e::class,
            'message' => mb_substr($this->configuration->redact($e->getMessage()), 0, 200),
        ]);
    }
}
