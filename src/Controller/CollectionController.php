<?php

declare(strict_types=1);

namespace App\Controller;

use App\User\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CollectionController extends AbstractController
{
    #[Route('/collection', name: 'app_collection')]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $query = $request->query->get('q');

        // In Produktion würdest du hier ein Repository-Call machen:
        // $cards = $this->tcgCardRepository->findBySearchAndUser($query, $user);

        $cards = $user->getCards();

        // Dummy-Daten Logik für die Demo
        if ($cards->isEmpty()) {
            $dummyData = [
                ['name' => 'Glurak', 'set' => 'Basis Set', 'rarity' => 'Rare Holo', 'imageUrl' => 'https://images.pokemontcg.io/base1/4_hires.png'],
                ['name' => 'Lugia', 'set' => 'Neo Genesis', 'rarity' => 'Rare Holo', 'imageUrl' => 'https://images.pokemontcg.io/neo1/9_hires.png'],
                ['name' => 'Dunkles Nachtara', 'set' => 'Neo Discovery', 'rarity' => 'Rare Holo', 'imageUrl' => 'https://images.pokemontcg.io/neo2/13_hires.png'],
                ['name' => 'Rayquaza VMAX', 'set' => 'Evolving Skies', 'rarity' => 'Ultra Rare', 'imageUrl' => 'https://images.pokemontcg.io/swsh7/111_hires.png'],
            ];

            if ($query) {
                $cards = array_filter($dummyData, fn($c) => str_contains(strtolower($c['name']), strtolower($query)));
            } else {
                $cards = $dummyData;
            }
        }

        return $this->render('collection/index.html.twig', [
            'cards' => $cards,
        ]);
    }
}
