<?php

namespace App\Controller;

use App\Shared\TcgCard\Factory\TcgCardFactory;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\TcgCardMatching\CardAnalyzerService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiScanController extends AbstractController
{
    public function __construct(
        private readonly CardAnalyzerService $cardAnalyzerService,
        private readonly TcgCardFactory $tcgCardFactory,
        private readonly TcgCardRepository $tcgCardRepository
    ) {}
    #[Route('/api/scan', name: 'app_api_scan')]
    public function index(Request $request): JsonResponse
    {
        $image = $request->files->get('image');

        if (!$image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        try {
            $extension = $image->getClientOriginalExtension();
            $movedImage = $image->move(__DIR__ . '/../../public/uploads', str_replace('.'.$extension, '', $image->getClientOriginalName()).'_'.(new \DateTimeImmutable())->getTimestamp().'.'.$extension);

            $cardRecognitionDto = $this->cardAnalyzerService->analyzeImage(Image::fromFile($movedImage->getPathname()));
            //$cardRecognitionDto = $this->cardAnalyzerService->analyzeImage(Image::fromFile(__DIR__.'/../../public/uploads/Medien (2).jpg'));

            if ($cardRecognitionDto->metadata->confidenceCardNumber < 0.9) {
                unlink($movedImage->getPathname());
                return $this->json([], Response::HTTP_BAD_REQUEST);
            }

            $this->tcgCardRepository->create($this->tcgCardFactory->createTcgCardFromCardRecognitionDto($cardRecognitionDto));

            return $this->json($movedImage->getFilename());
        } catch (UniqueConstraintViolationException) {
            return $this->json($movedImage->getFilename());
        } catch (FileException $e) {
            return $this->json($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
