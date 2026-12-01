<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(name: 'app_browse_')]
class BrowseController extends AbstractController
{
    /**
     * At most nine digits: anything else can never be an id, and a longer number would overflow the integer column.
     */
    private const string ID = '\d{1,9}';

    public function __construct(
        private readonly \App\Shared\TcgCard\Repository\TcgGameRepositoryInterface $gameRepo,
    ) {
    }

    #[Route('/browse', name: 'index')]
    public function index(): Response
    {
        return $this->render('browse/index.html.twig', [
            'games' => $this->gameRepo->findAll(),
        ]);
    }

    #[Route('/browse/game/{id}/sets', name: 'game_sets', requirements: [
        'id' => self::ID,
    ])]
    public function gameSets(TcgGame $game): Response
    {
        return $this->render('browse/_sets.html.twig', [
            'game' => $game,
            'sets' => $game->getSets(),
        ]);
    }

    #[Route('/browse/set/{id}/cards', name: 'set_cards', requirements: [
        'id' => self::ID,
    ])]
    public function setCards(TcgSet $set): Response
    {
        return $this->render('browse/_cards.html.twig', [
            'set' => $set,
            'cards' => $set->getCards(),
        ]);
    }
}
