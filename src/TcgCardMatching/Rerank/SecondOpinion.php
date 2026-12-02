<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

/**
 * When the matching asks for a second opinion and what a pick does; the web (MatchCardUseCase) and the evaluation
 * (RecognitionEvaluator) both use this, so that the evaluation measures what the web does. It is asked only when a
 * second opinion is configured, there are candidates and the vector search alone is not clear (not auto-saved): that
 * saves time and calls.
 */
final readonly class SecondOpinion
{
    public function __construct(
        private CandidateRerankerInterface $reranker,
        private RerankSettings $settings,
    ) {
    }

    /**
     * @param list<RerankCandidate> $candidates best score first, the ones that are shown
     * @param bool $clear whether the vector search alone is clear enough to save the best candidate
     *
     * @return RerankVerdict|null null when it was not asked
     */
    public function ask(string $jpeg, array $candidates, bool $clear): ?RerankVerdict
    {
        if ($clear || $candidates === [] || ! $this->settings->enabled()) {
            return null;
        }

        return $this->reranker->rerank($jpeg, $candidates);
    }

    /**
     * Whether a pick is saved without asking (MATCH_RERANK_AUTO_SAVE) or only moved to the front.
     */
    public function savesPick(): bool
    {
        return $this->settings->autoSave;
    }
}
