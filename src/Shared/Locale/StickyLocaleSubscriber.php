<?php

declare(strict_types=1);

namespace App\Shared\Locale;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The language chosen in the navbar (cookie set by LocaleController) overrides the browser language. The framework
 * takes the locale of a request from the "_locale" attribute first and from Accept-Language only when there is none,
 * so the cookie is turned into that attribute. This runs before the router, so the language is also known when no
 * route matches (the 404 page): the framework's own listener (set_locale_from_accept_language) only runs after a route
 * matched, so without a cookie the Accept-Language choice is made here as well.
 */
final readonly class StickyLocaleSubscriber implements EventSubscriberInterface
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        #[Autowire('%kernel.enabled_locales%')]
        private array $enabledLocales,
    ) {
    }

    /**
     * @return array<string, array{string, int}>
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 40],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $locale = $request->cookies->get(LocaleController::COOKIE);
        if (\is_string($locale) && \in_array($locale, $this->enabledLocales, true)) {
            $request->attributes->set('_locale', $locale);
            $request->setLocale($locale);

            return;
        }

        $preferred = $request->getPreferredLanguage($this->enabledLocales);
        if ($preferred !== null) {
            $request->setLocale($preferred);
        }
    }

    /**
     * The answer depends on the cookie as well as on Accept-Language (which the framework adds itself).
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getResponse()->setVary('Cookie', false);
        }
    }
}
