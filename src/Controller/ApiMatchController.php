<?php

namespace App\Controller;

use App\Factory\TcgCardFactory;
use App\Query\MatchQuery;
use App\Query\MatchQueryHandler;
use App\Repository\TcgCardRepository;
use App\Service\CardAnalyzerService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiMatchController extends AbstractController
{
    public function __construct(
        private readonly MatchQueryHandler $matchQueryHandler
    ) {}
    #[Route('/api/match', name: 'app_api_match')]
    public function index(Request $request): JsonResponse
    {
        $image = $request->files->get('image');

        if (!$image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $scannedImage = Image::fromFile($image->getPathname())->asDataUrl();

        $command = new MatchQuery(null, $scannedImage, 1);
        $matchQueryResult = $this->matchQueryHandler->__invoke($command);

        return new JsonResponse($matchQueryResult->rawMatches->first());
    }
}
