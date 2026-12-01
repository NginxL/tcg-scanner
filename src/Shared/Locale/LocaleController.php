<?php

declare(strict_types=1);

namespace App\Shared\Locale;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Stores the language chosen in the navbar or on the login page in a cookie, then goes back to the page the visitor
 * came from. POST only (it changes state), with a stateless CSRF token like the other forms.
 */
final class LocaleController extends AbstractController
{
    public const string COOKIE = 'locale';

    public const string CSRF_TOKEN_ID = 'locale';

    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
    ) {
    }

    #[Route('/language', name: 'app_language', methods: ['POST'])]
    public function __invoke(Request $request): RedirectResponse
    {
        $token = $request->request->get('_csrf_token');
        if (! $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, \is_string($token) ? $token : null)) {
            // Not createAccessDeniedException(): for a visitor who is not logged in that would redirect to the login page
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $locale = $request->request->get('_locale');
        if (! \is_string($locale) || ! \in_array($locale, $this->enabledLocales, true)) {
            throw $this->createNotFoundException();
        }

        $response = new RedirectResponse($this->safeTarget($request->request->get('return')));
        $response->headers->setCookie(Cookie::create(self::COOKIE, $locale)
            ->withExpires(new \DateTimeImmutable('+1 year', new \DateTimeZone('UTC')))
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $response;
    }

    /**
     * Only a path of this site is a valid way back; anything else (another host, "//host", "/\host") goes to the start page.
     */
    private function safeTarget(mixed $target): string
    {
        if (\is_string($target) && preg_match('#^/(?![/\\\\])[^\x00-\x1f]*$#', $target) === 1) {
            return $target;
        }

        return $this->generateUrl('app_home');
    }
}
