<?php

namespace App\Controller;

use App\Dto\CardRecognitionDto;
use App\Factory\TcgCardFactory;
use App\Query\MatchQuery;
use App\Query\MatchQueryHandler;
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
        TcgCardFactory $tcgCardFactory,
        #[Autowire(service: 'ai.traceable_platform.vertexai')]
        PlatformInterface $platform,
        MatchQueryHandler $handler
    ): Response
    {
        $query = new MatchQuery($data['prompt'] ?? null, Image::fromFile(__DIR__.'/../../public/uploads/card_1771271906.jpg')->asDataUrl());
        $result = $handler->__invoke($query);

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
