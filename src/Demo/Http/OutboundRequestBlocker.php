<?php

declare(strict_types=1);

namespace App\Demo\Http;

use App\Demo\DemoCatalog;
use App\Demo\Exception\OutboundRequestBlockedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Response factory of the MockHttpClient that replaces the HTTP clients in the demo environment: no request
 * leaves the container, every attempt fails loudly (and is logged) instead of silently reaching a paid API.
 */
#[When(DemoCatalog::ENVIRONMENT)]
final readonly class OutboundRequestBlocker
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(string $method, string $url): ResponseInterface
    {
        $message = \sprintf('Outbound HTTP request blocked in demo mode: %s %s', $method, $url);
        $this->logger->error($message);

        throw new OutboundRequestBlockedException($message);
    }
}
