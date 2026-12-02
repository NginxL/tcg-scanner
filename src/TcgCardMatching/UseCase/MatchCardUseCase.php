<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use Symfony\AI\Platform\Message\Content\Image;

final readonly class MatchCardUseCase
{
    public function __construct(
        private CardMatcherInterface $cardMatcher,
        private TcgCardRepositoryInterface $tcgCardRepository,
        private MatchPolicy $policy,
    ) {
    }

    public function __invoke(Image $image): MatchResult
    {
        $allMatches = $this->cardMatcher->match(new MatchQuery(null, $image->asDataUrl()));
        $shown = array_values(array_filter(
            $allMatches,
            fn (MatchCandidate $c): bool => $this->policy->isShown($c->score),
        ));
        usort($shown, static fn (MatchCandidate $a, MatchCandidate $b): int => $b->score <=> $a->score);

        if ($shown === []) {
            return new MatchResult([]);
        }

        $candidates = $this->buildCandidateList(\array_slice($shown, 0, $this->policy->maxCandidates));

        return new MatchResult($candidates, $this->shouldAutoSave($candidates));
    }

    /**
     * @param list<MatchResultCandidate> $candidates best first
     */
    private function shouldAutoSave(array $candidates): bool
    {
        if ($candidates === []) {
            return false;
        }

        return $this->policy->shouldAutoSave($candidates[0]->score, ($candidates[1] ?? null)?->score);
    }

    /**
     * @param list<MatchCandidate> $shown
     * @return list<MatchResultCandidate>
     */
    private function buildCandidateList(array $shown): array
    {
        $cardsByFindId = $this->loadCardsByFindId($shown);

        $candidates = [];
        foreach ($shown as $candidate) {
            $card = $cardsByFindId[$candidate->tcgCard->findId] ?? null;
            if ($card !== null) {
                $candidates[] = new MatchResultCandidate($candidate->score, $card);
            }
        }

        return $candidates;
    }

    /**
     * @param list<MatchCandidate> $shown
     * @return array<string, TcgCard>
     */
    private function loadCardsByFindId(array $shown): array
    {
        $findIds = array_map(static fn (MatchCandidate $c): string => $c->tcgCard->findId, $shown);
        $cardsByFindId = [];
        foreach ($this->tcgCardRepository->findBy([
            'findId' => $findIds,
        ]) as $card) {
            $findId = $card->getFindId();
            if ($findId !== null) {
                $cardsByFindId[$findId->value()] = $card;
            }
        }

        return $cardsByFindId;
    }
}
