<?php

declare(strict_types=1);

namespace App\Controller;

use App\Demo\DemoCard;
use App\Demo\DemoCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class MatchController extends AbstractController
{
    public function __construct(
        // Only a service in the demo environment (null everywhere else)
        private readonly ?DemoCatalog $demoCatalog = null,
    ) {
    }

    #[Route('/match', name: 'app_match')]
    #[IsGranted('ROLE_USER')]
    public function index(): Response
    {
        return $this->render('home/match.html.twig', [
            'controller_name' => 'HomeController',
            'demo_samples' => $this->demoSamples(),
        ]);
    }

    /**
     * @return list<array{name: string, code: string, url: string}>
     */
    private function demoSamples(): array
    {
        $catalog = $this->demoCatalog;
        if (! $catalog instanceof DemoCatalog) {
            return [];
        }

        return array_map(
            static fn (DemoCard $card): array => [
                'name' => $card->name,
                'code' => $card->code,
                'url' => $catalog->imageUrl($card->imageFile),
            ],
            $catalog->cards(),
        );
    }
}
