<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\DocumentManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SettingsController extends AbstractController
{
    #[Route('/settings', name: 'app_settings')]
    public function index(
        DocumentManager $documentManager,
    ): Response
    {
        $cards = $documentManager->getRepository(TcgCard::class)->findAll();
        return $this->render('home/index.html.twig', [
            'controller_name' => 'HomeController',
            'cards' => $cards
        ]);
    }
}
