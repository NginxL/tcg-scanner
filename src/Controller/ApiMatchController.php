<?php

declare(strict_types=1);

namespace App\Controller;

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
    #[Route('/api/match', name: 'app_api_match')]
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

        $command = new MatchQuery(null, $scannedImage, 1);
        $matchQueryResult = $this->matchQueryHandler->__invoke($command);

        $firstResult = $matchQueryResult->rawMatches->first() ?: null;
        $tcgCard = null;
        if ($firstResult instanceof MatchCandidate && $firstResult->score > 0.85) {
            $tcgCard = $this->tcgCardRepository->findOneBy(['findId' => $firstResult->tcgCard->findId]);
            if ($tcgCard !== null) {
                $user->addCard($tcgCard);
                $this->entityManager->flush();
            }
        }
        return new JsonResponse([
            'match' => $firstResult !== null ? ['score' => $firstResult->score] : null,
            'tcgCard' => $tcgCard !== null ? ['name' => $tcgCard->getName(), 'findId' => $tcgCard->getFindId()] : null,
        ]);
    }
}
