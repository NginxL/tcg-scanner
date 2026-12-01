<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Turns every unhandled exception on /api/* into a generic JSON error.
 *
 * Provider, MongoDB and Doctrine exception messages can contain hostnames, queries or credentials
 * hints, so the detail is logged by the framework's ErrorListener (priority 0, before this subscriber) and never sent to the browser. Security exceptions are left
 * to the firewall so that anonymous requests are still redirected to the login page.
 */
final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    /**
     * @return array<string, array{string, int}>
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // Priority below the security ExceptionListener (1) so it can handle auth failures first.
        return [
            KernelEvents::EXCEPTION => ['onKernelException', -10],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (! str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $throwable = $event->getThrowable();
        if ($throwable instanceof AccessDeniedException || $throwable instanceof AuthenticationException) {
            return;
        }

        if ($throwable instanceof DailyRecognitionLimitReachedException) {
            $event->setResponse(new JsonResponse([
                'error' => 'The daily recognition budget is used up',
            ], Response::HTTP_SERVICE_UNAVAILABLE, [
                'Retry-After' => (string) max(1, $throwable->retryAfter->getTimestamp() - time()),
            ]));

            return;
        }

        if ($throwable instanceof VectorizationFailedException || $throwable instanceof VectorSearchFailedException) {
            $event->setResponse(new JsonResponse([
                'error' => 'The recognition service is unavailable',
            ], Response::HTTP_BAD_GATEWAY));

            return;
        }

        $status = $throwable instanceof HttpExceptionInterface ? $throwable->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
        $event->setResponse(new JsonResponse([
            'error' => $status >= Response::HTTP_INTERNAL_SERVER_ERROR ? 'Internal server error' : (Response::$statusTexts[$status] ?? 'Error'),
        ], $status, $throwable instanceof HttpExceptionInterface ? $throwable->getHeaders() : []));
    }
}
