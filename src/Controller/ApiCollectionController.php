<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * JSON endpoints on the collection for the scan page. Protected like POST /api/match/confirm: same stateless CSRF
 * token and header (ApiMatchController), same firewall rule, errors in the same `{"error": "..."}` format.
 */
final class ApiCollectionController extends AbstractController
{
    public function __construct(
        private readonly TcgCardRepositoryInterface $tcgCards,
        private readonly CollectionEntryRepositoryInterface $collection,
    ) {
    }

    /**
     * Takes back one copy of a card (the undo of POST /api/match/confirm). A card the user does not own changes
     * nothing and is answered with `removed: false`.
     */
    #[Route('/api/collection/decrease', name: 'app_api_collection_decrease', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function decrease(Request $request): JsonResponse
    {
        if (! $this->isCsrfTokenValid(ApiMatchController::CSRF_TOKEN_ID, $request->headers->get(ApiMatchController::CSRF_HEADER))) {
            return $this->json([
                'error' => 'Invalid CSRF token',
            ], Response::HTTP_FORBIDDEN);
        }

        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $body = json_decode((string) $request->getContent(), true);
        $findId = \is_array($body) ? ($body['findId'] ?? null) : null;
        if (! \is_string($findId) || $findId === '') {
            return $this->json([
                'error' => 'findId is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        $card = $this->tcgCards->findOneBy([
            'findId' => $findId,
        ]);
        if (! $card instanceof TcgCard) {
            return $this->json([
                'error' => 'Card not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $owned = $this->collection->quantityOf($user, $card) > 0;
        $quantity = $owned ? $this->collection->decrease($user, $card) : 0;

        return $this->json([
            'tcgCard' => [
                'name' => $card->getName() ?? '',
                'findId' => $findId,
                'quantity' => $quantity,
            ],
            'removed' => $owned,
        ]);
    }
}
