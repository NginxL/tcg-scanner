<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;
use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ApiMatchController extends AbstractController
{
    public function __construct(
        private readonly CardMatcherInterface $matchQueryHandler,
        private readonly TcgCardRepositoryInterface $tcgCardRepository,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'limiter.api_match')]
        private readonly RateLimiterFactory $apiMatchLimiter,
    ) {
    }

    #[Route('/api/match', name: 'app_api_match', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): JsonResponse
    {
        $limiter = $this->apiMatchLimiter->create($request->getClientIp() ?? 'anonymous');
        if ($limiter->consume()->isAccepted() === false) {
            return $this->json([
                'error' => 'Rate limit exceeded',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $image = $request->files->get('image');
        if (! $image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $scannedImage = Image::fromFile($image->getPathname())->asDataUrl();
        $matchQueryResult = $this->matchQueryHandler->match(new MatchQuery(null, $scannedImage));

        /** @var list<MatchCandidate> $allMatches */
        $allMatches = $matchQueryResult->rawMatches->toArray();
        $highScore = array_values(array_filter(
            $allMatches,
            static fn (MatchCandidate $c): bool => $c->score > 0.85,
        ));

        if ($highScore === []) {
            return new JsonResponse([
                'candidates' => [],
            ]);
        }

        return new JsonResponse([
            'candidates' => $this->buildCandidateList($highScore),
        ]);
    }

    #[Route('/api/match/confirm', name: 'app_api_match_confirm', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function confirm(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        /** @var array{findId?: string} $body */
        $body = json_decode((string) $request->getContent(), true) ?? [];
        $findId = $body['findId'] ?? '';

        if ($findId === '') {
            return $this->json([
                'error' => 'findId is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        $tcgCard = $this->tcgCardRepository->findOneBy([
            'findId' => $findId,
        ]);
        if ($tcgCard === null) {
            return $this->json([
                'error' => 'Card not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $user->addCard($tcgCard);
        $this->entityManager->flush();

        return new JsonResponse([
            'tcgCard' => [
                'name' => $tcgCard->getName(),
                'findId' => $tcgCard->getFindId(),
            ],
        ]);
    }

    /**
     * @param list<MatchCandidate> $highScore
     * @return list<array{score: float, tcgCard: array{name: string|null, findId: string|null}}>
     */
    private function buildCandidateList(array $highScore): array
    {
        $cardsByFindId = $this->loadCardsByFindId($highScore);

        $candidates = [];
        foreach ($highScore as $candidate) {
            $card = $cardsByFindId[$candidate->tcgCard->findId] ?? null;
            if ($card !== null) {
                $candidates[] = [
                    'score' => $candidate->score,
                    'tcgCard' => [
                        'name' => $card->getName(),
                        'findId' => $card->getFindId(),
                    ],
                ];
            }
        }

        return $candidates;
    }

    /**
     * @param list<MatchCandidate> $highScore
     * @return array<string, TcgCardEntity>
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
                $cardsByFindId[$findId] = $card;
            }
        }

        return $cardsByFindId;
    }
}
