<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class MatchController extends AbstractController
{
    #[Route('/match', name: 'app_match')]
    #[IsGranted('ROLE_USER')]
    public function index(): Response
    {
        return $this->render('home/match.html.twig', [
            'controller_name' => 'HomeController',
        ]);
    }
}
