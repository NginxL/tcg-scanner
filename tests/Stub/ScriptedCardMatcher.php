<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;

/**
 * Answers every call with the next entry of a script: a list of candidates (find id => score) or an exception to
 * throw. Like the real MatchQueryHandler it takes one unit of the budget per call, right before the "paid" part.
 */
final class ScriptedCardMatcher implements CardMatcherInterface
{
    /**
     * @var list<MatchQuery>
     */
    private array $queries = [];

    /**
     * @param list<array<string, float>|\Throwable> $script
     */
    public function __construct(
        private array $script,
        private readonly ?RecognitionBudgetInterface $budget = null,
    ) {
    }

    /**
     * @return list<MatchQuery> the questions asked so far
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * @return list<MatchCandidate>
     */
    #[\Override]
    public function match(MatchQuery $query): array
    {
        $this->queries[] = $query;
        $this->budget?->consume();
        $answer = array_shift($this->script) ?? [];
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        $candidates = [];
        foreach ($answer as $findId => $score) {
            $candidate = new MatchCandidate();
            $candidate->tcgCard = new TcgCard((string) $findId, 'Sample Card', []);
            $candidate->score = $score;
            $candidates[] = $candidate;
        }

        return $candidates;
    }
}
