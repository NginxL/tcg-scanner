<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;
use Doctrine\ODM\MongoDB\DocumentManager;
use Symfony\AI\Platform\Message\Content\Image;

final readonly class MatchCardUseCase
{
    private const float SCORE_THRESHOLD = 0.85;

    public function __construct(
        private CardMatcherInterface $cardMatcher,
        private TcgCardRepositoryInterface $tcgCardRepository,
        private DocumentManager $documentManager,
    ) {
    }

    public function __invoke(Image $image): MatchResult
    {
        $scannedImage = $image->asDataUrl();
        $matchQueryResult = $this->cardMatcher->match(new MatchQuery(null, $scannedImage));

        $this->documentManager->persist($matchQueryResult);
        $this->documentManager->flush();

        /** @var list<MatchCandidate> $allMatches */
        $allMatches = $matchQueryResult->rawMatches->toArray();
        $highScore = array_values(array_filter(
            $allMatches,
            static fn (MatchCandidate $c): bool => $c->score > self::SCORE_THRESHOLD,
        ));

        if ($highScore === []) {
            return new MatchResult([]);
        }

        return new MatchResult($this->buildCandidateList($highScore));
    }

    /**
     * @param list<MatchCandidate> $highScore
     * @return list<MatchResultCandidate>
     */
    private function buildCandidateList(array $highScore): array
    {
        $cardsByFindId = $this->loadCardsByFindId($highScore);

        $candidates = [];
        foreach ($highScore as $candidate) {
            $card = $cardsByFindId[$candidate->tcgCard->findId] ?? null;
            if ($card !== null) {
                $candidates[] = new MatchResultCandidate($candidate->score, $card);
            }
        }

        return $candidates;
    }

    /**
     * @param list<MatchCandidate> $highScore
     * @return array<string, TcgCard>
     */
    private function loadCardsByFindId(array $highScore): array
    {
        $findIds = array_map(static fn (MatchCandidate $c): string => $c->tcgCard->findId, $highScore);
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
