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
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image as ImageConstraint;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ApiMatchController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'api_match';

    public const string CSRF_HEADER = 'X-CSRF-Token';

    private const string MAX_UPLOAD_SIZE = '5Mi';

    /**
     * @var list<string>
     */
    private const array ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly MatchCardUseCase $matchCardUseCase,
        private readonly ConfirmMatchUseCase $confirmMatchUseCase,
        private readonly ValidatorInterface $validator,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.api_match')]
        private readonly RateLimiterFactoryInterface $apiMatchLimiter,
        #[Autowire('%app.demo_mode%')]
        private readonly bool $demoMode = false,
    ) {
    }

    #[Route('/api/match', name: 'app_api_match', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): JsonResponse
    {
        if (! $this->hasValidCsrfToken($request)) {
            return $this->csrfRejection();
        }

        // Keyed by the authenticated user, not the client IP: behind a proxy / NAT the IP is shared or spoofable.
        $limiter = $this->apiMatchLimiter->create($this->getUser()?->getUserIdentifier() ?? 'anonymous');
        if (! $limiter->consume()->isAccepted()) {
            return $this->json([
                'error' => 'Rate limit exceeded',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $image = $request->files->get('image');
        if (! $image instanceof UploadedFile) {
            return $this->json([
                'error' => 'An image file is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        $violation = $this->findUploadViolation($image);
        if ($violation instanceof ConstraintViolationInterface) {
            return $this->json([
                'error' => (string) $violation->getMessage(),
            ], $this->statusForViolation($violation));
        }

        // The upload is analysed straight from PHP's temp path and is never stored.
        $matchResult = ($this->matchCardUseCase)(Image::fromFile($image->getPathname()));

        $response = [
            'candidates' => $matchResult->toArray(),
            'autoSave' => $matchResult->autoSave,
        ];
        if ($matchResult->secondOpinion instanceof \App\TcgCardMatching\Rerank\RerankVerdict) {
            $response['secondOpinion'] = [
                'source' => $matchResult->secondOpinion->source,
                'picked' => $matchResult->secondOpinion->pickedFindId !== null,
            ];
        }
        if ($this->demoMode && $matchResult->candidates === []) {
            $response['notice'] = $this->translator->trans('scan.demo.notice');
        }

        return new JsonResponse($response);
    }

    #[Route('/api/match/confirm', name: 'app_api_match_confirm', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function confirm(Request $request): JsonResponse
    {
        if (! $this->hasValidCsrfToken($request)) {
            return $this->csrfRejection();
        }

        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $body = json_decode((string) $request->getContent(), true);
        $findId = \is_array($body) ? ($body['findId'] ?? null) : null;

        if (! \is_string($findId) || $findId === '') {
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

    /**
     * Stateless CSRF check (SameOriginCsrfTokenManager): the page sends the token in a custom header, which a
     * cross-site form cannot set and a cross-site fetch() cannot send without a CORS preflight, and the manager
     * additionally requires a same-origin Sec-Fetch-Site / Origin / Referer (or a double-submit cookie).
     */
    private function hasValidCsrfToken(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->headers->get(self::CSRF_HEADER));
    }

    private function csrfRejection(): JsonResponse
    {
        return $this->json([
            'error' => 'Invalid CSRF token',
        ], Response::HTTP_FORBIDDEN);
    }

    private function findUploadViolation(UploadedFile $image): ?ConstraintViolationInterface
    {
        $violations = $this->validator->validate($image, new ImageConstraint(
            maxSize: self::MAX_UPLOAD_SIZE,
            mimeTypes: self::ALLOWED_MIME_TYPES,
            maxSizeMessage: 'The image is too large (max. 5 MB).',
            mimeTypesMessage: 'Only JPEG, PNG and WebP images are accepted.',
            uploadIniSizeErrorMessage: 'The image is too large (max. 5 MB).',
        ));

        return $violations->count() > 0 ? $violations->get(0) : null;
    }

    private function statusForViolation(ConstraintViolationInterface $violation): int
    {
        return match ($violation->getCode()) {
            // PHP itself flags uploads above upload_max_filesize with UPLOAD_ERR_INI_SIZE before our constraint runs
            File::TOO_LARGE_ERROR, (string) \UPLOAD_ERR_INI_SIZE, (string) \UPLOAD_ERR_FORM_SIZE => Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            File::INVALID_MIME_TYPE_ERROR => Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
            default => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }
}
