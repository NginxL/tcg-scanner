<?php

namespace App\Controller;

use App\Dto\CardRecognitionDto;
use App\Factory\TcgCardFactory;
use App\Repository\TcgCardRepository;
use App\Service\CardAnalyzerService;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(
        TcgCardRepository $tcgCardRepository,
        CardAnalyzerService $cardAnalyzerService,
        TcgCardFactory $tcgCardFactory
    ): Response
    {
        //$cardRecognitionDto = $cardAnalyzerService->analyzeImage(Image::fromFile(__DIR__.'/../../public/uploads/Medien (2).jpg'));
        //dump($cardRecognitionDto);
        //$tcgCard = $tcgCardFactory->createTcgCardFromCardRecognitionDto($cardRecognitionDto);
        //dump($tcgCard);
        //$tcgCardRepository->create($tcgCard);
        $cards = $tcgCardRepository->findAll();
        return $this->render('home/index.html.twig', [
            'controller_name' => 'HomeController',
            'cards' => $cards
        ]);
    }
}
