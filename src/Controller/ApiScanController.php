<?php

declare(strict_types=1);

namespace App\Controller;

use App\TcgCardMatching\Exception\DegradedServiceException;
use App\TcgCardMatching\Exception\LowConfidenceException;
use App\TcgCardMatching\UseCase\ScanCardUseCase;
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
        private readonly ScanCardUseCase $scanCardUseCase,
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

        try {
            $scanResult = ($this->scanCardUseCase)($image);

            return $this->json($scanResult->filename);
        } catch (DegradedServiceException $e) {
            return $this->json([
                'error' => 'AI service temporarily unavailable',
                'reason' => $e->getMessage(),
            ], Response::HTTP_SERVICE_UNAVAILABLE, [
                'Retry-After' => '30',
            ]);
        } catch (LowConfidenceException) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        } catch (FileException $e) {
            return $this->json($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
