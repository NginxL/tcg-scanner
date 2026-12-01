<?php

declare(strict_types=1);

namespace App\Tests\Shared\Http;

use App\Shared\Http\ApiExceptionSubscriber;
use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[CoversClass(ApiExceptionSubscriber::class)]
final class ApiExceptionSubscriberTest extends TestCase
{
    public function testUnexpectedExceptionBecomesGenericJson(): void
    {
        $event = $this->event('/api/match', new \RuntimeException('mongodb://root:s3cr3t@mongodb'));
        new ApiExceptionSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"error":"Internal server error"}', $response->getContent());
    }

    public function testHttpExceptionKeepsStatusButNotMessage(): void
    {
        $event = $this->event('/api/match/confirm', new NotFoundHttpException('Voyage said: key abc'));
        new ApiExceptionSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('{"error":"Not Found"}', $response->getContent());
    }

    public function testRecognitionFailuresBecomeBadGateway(): void
    {
        foreach ([
            VectorizationFailedException::fromPrevious('v', new \RuntimeException('secret')),
            VectorSearchFailedException::fromPrevious('s', new \RuntimeException('secret')),
        ] as $exception) {
            $event = $this->event('/api/match', $exception);
            new ApiExceptionSubscriber()->onKernelException($event);

            $response = $event->getResponse();
            self::assertNotNull($response);
            self::assertSame(502, $response->getStatusCode());
            self::assertSame('{"error":"The recognition service is unavailable"}', $response->getContent());
        }
    }

    public function testUsedUpDailyBudgetBecomesServiceUnavailableWithRetryAfter(): void
    {
        $event = $this->event('/api/match', new DailyRecognitionLimitReachedException(new \DateTimeImmutable('+2 hours')));
        new ApiExceptionSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"error":"The daily recognition budget is used up"}', $response->getContent());
        self::assertEqualsWithDelta(7200, (int) $response->headers->get('Retry-After'), 5);
    }

    public function testNonApiPathsAndSecurityExceptionsAreLeftAlone(): void
    {
        $subscriber = new ApiExceptionSubscriber();

        $web = $this->event('/collection', new \RuntimeException('boom'));
        $subscriber->onKernelException($web);
        self::assertNull($web->getResponse());

        $denied = $this->event('/api/match', new AccessDeniedException());
        $subscriber->onKernelException($denied);
        self::assertNull($denied->getResponse());
    }

    private function event(string $path, \Throwable $throwable): ExceptionEvent
    {
        return new ExceptionEvent(
            self::createStub(\Symfony\Component\HttpKernel\HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
    }
}
