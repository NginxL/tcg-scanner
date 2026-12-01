<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Shared\Http\ContentSecurityPolicySubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every response of the application carries the strict Content-Security-Policy: pages, redirects and error pages.
 */
#[CoversClass(ContentSecurityPolicySubscriber::class)]
final class ContentSecurityPolicyTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function pageProvider(): iterable
    {
        yield 'login page' => ['/login', 200];
        yield 'redirect to the login page' => ['/match', 302];
        yield 'error page (404)' => ['/no-such-page', 404];
    }

    #[DataProvider('pageProvider')]
    public function testResponseCarriesTheStrictPolicy(string $path, int $status): void
    {
        // debug: false: with the kernel in debug mode Symfony removes the header from its own exception page, which
        // needs inline code. The production error page is a template of this application.
        $client = self::createClient([
            'debug' => false,
        ]);
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, $path);

        self::assertResponseStatusCodeSame($status);
        $directives = $this->directives((string) $client->getResponse()->headers->get('Content-Security-Policy'));

        self::assertSame(["'self'"], $directives['default-src'] ?? null);
        self::assertSame(["'self'"], $directives['script-src'] ?? null, 'scripts only from our own origin, no inline code');
        // Own origin plus the nonce of Turbo's progress bar style: no 'unsafe-inline'
        self::assertCount(2, $directives['style-src'] ?? []);
        self::assertSame("'self'", $directives['style-src'][0]);
        self::assertMatchesRegularExpression("/^'nonce-[0-9a-f]{32}'$/", $directives['style-src'][1]);
        self::assertSame(["'self'"], $directives['connect-src'] ?? null);
        self::assertSame(["'none'"], $directives['object-src'] ?? null);
        self::assertSame(["'self'"], $directives['base-uri'] ?? null);
        self::assertSame(["'self'"], $directives['form-action'] ?? null);
        self::assertSame(["'none'"], $directives['frame-ancestors'] ?? null);
        self::assertSame(["'self'", 'https:', 'data:'], $directives['img-src'] ?? null);
        self::assertStringNotContainsString('unsafe-', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testPageHandsTheNonceToTurbo(): void
    {
        $client = self::createClient();
        $crawler = $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login');

        $nonce = (string) $crawler->filter('meta[name="csp-nonce"]')->attr('content');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $nonce);
        self::assertStringContainsString("'nonce-" . $nonce . "'", (string) $client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testErrorPageNeedsNoInlineStyleOrScript(): void
    {
        $client = self::createClient([
            'debug' => false,
        ]);
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/no-such-page');

        self::assertResponseStatusCodeSame(404);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Not Found', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString(' style=', $html);
    }

    /**
     * @return array<string, list<string>>
     */
    private function directives(string $policy): array
    {
        $directives = [];
        foreach (explode(';', $policy) as $directive) {
            $parts = preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY);
            if ($parts === false) {
                continue;
            }
            if ($parts === []) {
                continue;
            }
            $name = array_shift($parts);
            $directives[$name] = $parts;
        }

        return $directives;
    }
}
