<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ApiMatchController extends AbstractController
{
    public function __construct(
        private readonly MatchQueryHandler $matchQueryHandler,
        private readonly TcgCardRepository $tcgCardRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    #[Route('/api/match', name: 'app_api_match', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $image = $request->files->get('image');
        if (!$image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $scannedImage = Image::fromFile($image->getPathname())->asDataUrl();

        $matchQueryResult = $this->matchQueryHandler->__invoke(new MatchQuery(null, $scannedImage));

        /** @var MatchCandidate[] $highScore */
        $highScore = array_values(array_filter(
            $matchQueryResult->rawMatches->toArray(),
            fn (MatchCandidate $c) => $c->score > 0.85,
        ));

        if ($highScore === []) {
            return new JsonResponse(['candidates' => []]);
        }

        $findIds = array_map(fn (MatchCandidate $c) => $c->tcgCard->findId, $highScore);
        /** @var array<string, TcgCardEntity> $cardsByFindId */
        $cardsByFindId = [];
        foreach ($this->tcgCardRepository->findBy(['findId' => $findIds]) as $card) {
            $cardsByFindId[$card->getFindId()] = $card;
        }

        $candidates = [];
        foreach ($highScore as $candidate) {
            $card = $cardsByFindId[$candidate->tcgCard->findId] ?? null;
            if ($card !== null) {
                $candidates[] = [
                    'score'   => $candidate->score,
                    'tcgCard' => ['name' => $card->getName(), 'findId' => $card->getFindId()],
                ];
            }
        }

        return new JsonResponse(['candidates' => $candidates]);
    }

    #[Route('/api/match/confirm', name: 'app_api_match_confirm', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function confirm(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        /** @var array{findId?: string} $body */
        $body = json_decode((string) $request->getContent(), true) ?? [];
        $findId = $body['findId'] ?? '';

        if ($findId === '') {
            return $this->json(['error' => 'findId is required'], Response::HTTP_BAD_REQUEST);
        }

        $tcgCard = $this->tcgCardRepository->findOneBy(['findId' => $findId]);
        if ($tcgCard === null) {
            return $this->json(['error' => 'Card not found'], Response::HTTP_NOT_FOUND);
        }

        $user->addCard($tcgCard);
        $this->entityManager->flush();

        return new JsonResponse([
            'tcgCard' => ['name' => $tcgCard->getName(), 'findId' => $tcgCard->getFindId()],
        ]);
    }
}
