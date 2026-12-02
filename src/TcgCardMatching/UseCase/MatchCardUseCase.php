<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use Symfony\AI\Platform\Message\Content\Image;

final readonly class MatchCardUseCase
{
    public function __construct(
        private CardMatcherInterface $cardMatcher,
        private TcgCardRepositoryInterface $tcgCardRepository,
        private MatchPolicy $policy,
        private ?SecondOpinion $secondOpinion = null,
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

        $autoSave = $this->shouldAutoSave($candidates);
        $verdict = $this->secondOpinion?->ask($image->asBinary(), array_map($this->rerankCandidate(...), $candidates), $autoSave);
        if (! $verdict instanceof RerankVerdict) {
            return new MatchResult($candidates, $autoSave);
        }

        return $this->withVerdict($candidates, $verdict);
    }

    /**
     * A pick moves the picked candidate to the front and, with MATCH_RERANK_AUTO_SAVE, makes it the one that is saved.
     *
     * @param list<MatchResultCandidate> $candidates
     */
    private function withVerdict(array $candidates, RerankVerdict $verdict): MatchResult
    {
        $picked = array_find($candidates, static fn (MatchResultCandidate $c): bool => $verdict->pickedFindId !== null && $c->card->getFindId()?->value() === $verdict->pickedFindId);
        if (! $picked instanceof MatchResultCandidate) {
            return new MatchResult($candidates, false, RerankVerdict::undecided($verdict->source, $verdict->detail));
        }
        $others = array_values(array_filter($candidates, static fn (MatchResultCandidate $c): bool => $c !== $picked));

        return new MatchResult([$picked, ...$others], $this->secondOpinion?->savesPick() ?? false, $verdict);
    }

    private function rerankCandidate(MatchResultCandidate $candidate): RerankCandidate
    {
        return new RerankCandidate(
            $candidate->card->getFindId()?->value() ?? '',
            $candidate->card->getName() ?? '',
            $candidate->card->getImage(),
            $candidate->score,
        );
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
