<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Puts the Content-Security-Policy on every response that the application produces: pages, redirects, JSON and the
 * error pages (exceptions are turned into responses before kernel.response). Caddy adds a deny-all fallback for what
 * never reaches Symfony (static files, errors of the web server itself), see frankenphp/Caddyfile.
 *
 * The policy is in ContentSecurityPolicy. A response that already carries its own policy keeps it. In the dev
 * environment the web profiler adds a nonce to script-src and style-src of this header (it parses the header of the
 * response), so the toolbar works while the app's own pages stay strict.
 */
final readonly class ContentSecurityPolicySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ContentSecurityPolicy $policy,
    ) {
    }

    /**
     * @return array<string, array{string, int}>
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // Before the web profiler (priority -128), which extends this header with its nonces
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $this->policy->header($event->getRequest()));
        }
    }
}
