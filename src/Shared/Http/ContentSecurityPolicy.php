<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/**
 * The Content-Security-Policy of the application and the one nonce that it contains.
 *
 * The policy allows no inline script, no inline style and no eval: all code and styles come from /build. The single
 * exception is a style nonce, because Turbo (the page navigation library) creates one <style> element for its
 * progress bar when it starts. Turbo takes the nonce from <meta name="csp-nonce"> (see templates/base.html.twig), so
 * exactly that element is allowed and no other inline style is. The nonce is random per request.
 */
final readonly class ContentSecurityPolicy
{
    private const string NONCE_ATTRIBUTE = '_csp_nonce';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Card images are loaded from the hosts of the card data (the importer stores absolute URLs), which are not known
     * statically: any https host is allowed for images, and nothing else is. data: covers the SVG backgrounds that
     * daisyUI inlines into the stylesheet. Fonts, media (the camera is a MediaStream, not a URL), workers and frames
     * fall back to default-src 'self'.
     */
    public function header(Request $request): string
    {
        return "default-src 'self'; script-src 'self'; style-src 'self' 'nonce-" . $this->nonceOf($request) . "'; "
            . "img-src 'self' https: data:; connect-src 'self'; object-src 'none'; base-uri 'self'; "
            . "form-action 'self'; frame-ancestors 'none'";
    }

    /**
     * The nonce of the current request, for the Turbo meta tag. Empty outside a request (console).
     */
    #[AsTwigFunction('csp_nonce')]
    public function nonce(): string
    {
        $request = $this->requestStack->getMainRequest();

        return $request instanceof Request ? $this->nonceOf($request) : '';
    }

    private function nonceOf(Request $request): string
    {
        $nonce = $request->attributes->get(self::NONCE_ATTRIBUTE);
        if (! \is_string($nonce)) {
            $nonce = bin2hex(random_bytes(16));
            $request->attributes->set(self::NONCE_ATTRIBUTE, $nonce);
        }

        return $nonce;
    }
}
