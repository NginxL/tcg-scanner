<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;

/**
 * A second opinion that answers from a script: the find id to pick (null for undecided), a finished verdict or an
 * exception to throw. It remembers the candidates it was asked about; without a script it is undecided.
 */
final class ScriptedReranker implements CandidateRerankerInterface
{
    /**
     * @var list<list<RerankCandidate>>
     */
    private array $asked = [];

    /**
     * @param list<string|RerankVerdict|\Throwable|null> $script
     */
    public function __construct(
        private array $script = [],
        private readonly string $source = 'stub',
    ) {
    }

    /**
     * @return list<list<RerankCandidate>> the candidates of every question so far
     */
    public function asked(): array
    {
        return $this->asked;
    }

    #[\Override]
    public function rerank(string $jpeg, array $candidates): RerankVerdict
    {
        $this->asked[] = $candidates;
        $answer = array_shift($this->script);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer instanceof RerankVerdict ? $answer : new RerankVerdict($answer, $this->source, 'scripted');
    }
}
