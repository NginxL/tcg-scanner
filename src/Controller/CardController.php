<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgSetRepositoryInterface;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CardController extends AbstractController
{
    public function __construct(
        private readonly TcgSetRepositoryInterface $sets,
        private readonly CollectionEntryRepositoryInterface $collection,
    ) {
    }

    #[Route('/card/{id}', name: 'app_card_show', requirements: [
        'id' => '\d{1,9}',
    ], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function show(TcgCard $card): Response
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('card/show.html.twig', [
            'card' => $card,
            'sets' => $this->sets->findByCard($card),
            'quantity' => $this->collection->quantityOf($user, $card),
        ]);
    }
}
