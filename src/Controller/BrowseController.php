<?php

namespace App\Controller;

use App\Entity\TcgGame;
use App\Entity\TcgSet;
use App\Repository\TcgGameRepository;
use App\Repository\TcgSetRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/browse', name: 'app_browse_')]
class BrowseController extends AbstractController
{
    #[Route('', name: 'index')]
    public function index(TcgGameRepository $gameRepo): Response
    {
        return $this->render('browse/index.html.twig', [
            'games' => $gameRepo->findAll(),
        ]);
    }

    #[Route('/game/{id}/sets', name: 'game_sets')]
    public function gameSets(TcgGame $game): Response
    {
        return $this->render('browse/_sets.html.twig', [
            'game' => $game,
            'sets'  => $game->getSets(),
        ]);
    }

    #[Route('/set/{id}/cards', name: 'set_cards')]
    public function setCards(TcgSet $set): Response
    {
        return $this->render('browse/_cards.html.twig', [
            'set'   => $set,
            'cards' => $set->getCards(),
        ]);
    }
}
