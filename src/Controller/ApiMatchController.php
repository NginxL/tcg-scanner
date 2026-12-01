<?php

declare(strict_types=1);

namespace App\Controller;

use App\TcgCardMatching\UseCase\ConfirmMatchUseCase;
use App\TcgCardMatching\UseCase\MatchCardUseCase;
use App\User\Entity\User;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ApiMatchController extends AbstractController
{
    public function __construct(
        private readonly MatchCardUseCase $matchCardUseCase,
        private readonly ConfirmMatchUseCase $confirmMatchUseCase,
        #[Autowire(service: 'limiter.api_match')]
        private readonly RateLimiterFactory $apiMatchLimiter,
    ) {
    }

    #[Route('/api/match', name: 'app_api_match', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): JsonResponse
    {
        $limiter = $this->apiMatchLimiter->create($request->getClientIp() ?? 'anonymous');
        if ($limiter->consume()->isAccepted() === false) {
            return $this->json([
                'error' => 'Rate limit exceeded',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $image = $request->files->get('image');
        if (! $image instanceof UploadedFile) {
            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $matchResult = ($this->matchCardUseCase)(Image::fromFile($image->getPathname()));

        return new JsonResponse([
            'candidates' => $matchResult->toArray(),
        ]);
    }

    #[Route('/api/match/confirm', name: 'app_api_match_confirm', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function confirm(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        /** @var array{findId?: string} $body */
        $body = json_decode((string) $request->getContent(), true) ?? [];
        $findId = $body['findId'] ?? '';

        if ($findId === '') {
            return $this->json([
                'error' => 'findId is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $confirmResult = ($this->confirmMatchUseCase)($findId, $user);
        } catch (NotFoundHttpException) {
            return $this->json([
                'error' => 'Card not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($confirmResult->toArray());
    }
}
