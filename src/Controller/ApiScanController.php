<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Factory\TcgCardFactory;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardAnalyzerInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ApiScanController extends AbstractController
{
    public function __construct(
        private readonly CardAnalyzerInterface $cardAnalyzerService,
        private readonly TcgCardFactory $tcgCardFactory,
        private readonly TcgCardRepositoryInterface $tcgCardRepository,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'limiter.api_scan')]
        private readonly RateLimiterFactory $apiScanLimiter,
    ) {
    }

    #[Route('/api/scan', name: 'app_api_scan', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): JsonResponse
    {
        $limiter = $this->apiScanLimiter->create($request->getClientIp() ?? 'anonymous');
        if ($limiter->consume()->isAccepted() === false) {
            return $this->json([
                'error' => 'Rate limit exceeded',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $image = $request->files->get('image');

        if (! $image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $extension = $image->getClientOriginalExtension();
        $movedImage = $image->move(__DIR__ . '/../../public/uploads', str_replace('.' . $extension, '', $image->getClientOriginalName()) . '_' . (new \DateTimeImmutable())->getTimestamp() . '.' . $extension);

        try {
            $cardRecognitionDto = $this->cardAnalyzerService->analyzeImage(Image::fromFile($movedImage->getPathname()));

            if ($cardRecognitionDto->metadata->confidenceCardNumber < 0.9) {
                unlink($movedImage->getPathname());
                return $this->json([], Response::HTTP_BAD_REQUEST);
            }

            $this->tcgCardRepository->create($this->tcgCardFactory->createTcgCardFromCardRecognitionDto($cardRecognitionDto));
            $this->entityManager->flush();

            return $this->json($movedImage->getFilename());
        } catch (UniqueConstraintViolationException) {
            return $this->json($movedImage->getFilename());
        } catch (FileException $e) {
            return $this->json($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
