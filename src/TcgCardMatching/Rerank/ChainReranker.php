<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

use Psr\Log\LoggerInterface;

/**
 * Asks the second opinions in their order until one is sure. A second opinion that throws or names a card that is not
 * a candidate counts as undecided (it should not happen; the match must not fail because of it). Built by
 * ChainRerankerFactory from MATCH_RERANKER.
 */
final readonly class ChainReranker implements CandidateRerankerInterface, \Countable
{
    /**
     * @param list<CandidateRerankerInterface> $rerankers in the order they are asked
     */
    public function __construct(
        private array $rerankers,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int<0, max> the number of second opinions that are asked
     */
    #[\Override]
    public function count(): int
    {
        return \count($this->rerankers);
    }

    #[\Override]
    public function rerank(string $jpeg, array $candidates): RerankVerdict
    {
        $sources = [];
        $details = [];
        foreach ($this->rerankers as $reranker) {
            $verdict = $this->ask($reranker, $jpeg, $candidates);
            if ($verdict->pickedFindId !== null) {
                return $verdict;
            }
            $sources[] = $verdict->source;
            $details[] = $verdict->source . ': ' . $verdict->detail;
        }

        return RerankVerdict::undecided(implode(',', $sources), implode('; ', $details));
    }

    /**
     * @param list<RerankCandidate> $candidates
     */
    private function ask(CandidateRerankerInterface $reranker, string $jpeg, array $candidates): RerankVerdict
    {
        try {
            $verdict = $reranker->rerank($jpeg, $candidates);
        } catch (\Throwable $e) {
            $this->logger->error('A second opinion failed', [
                'reranker' => $reranker::class,
                'exception' => $e,
            ]);

            return RerankVerdict::undecided($reranker::class, 'failed: ' . $e::class);
        }
        if ($verdict->pickedFindId !== null && ! array_any($candidates, static fn (RerankCandidate $c): bool => $c->findId === $verdict->pickedFindId)) {
            $this->logger->error('A second opinion named a card that is not a candidate', [
                'source' => $verdict->source,
            ]);

            return RerankVerdict::undecided($verdict->source, 'named a card that is not a candidate');
        }

        return $verdict;
    }
}
