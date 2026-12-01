<?php

declare(strict_types=1);

namespace App\Tests\Functional\Locale;

use App\Shared\Locale\LocaleController;
use App\Shared\Locale\StickyLocaleSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The language follows the browser (Accept-Language, fallback English) and the choice in the navbar overrides it.
 */
#[CoversClass(LocaleController::class)]
#[CoversClass(StickyLocaleSubscriber::class)]
final class LanguageNegotiationTest extends WebTestCase
{
    /**
     * @return iterable<string, array{?string, string, string}>
     */
    public static function browserLanguageProvider(): iterable
    {
        yield 'German' => ['de-DE,de;q=0.9,en;q=0.8', 'de', 'Willkommen zurück'];
        yield 'German first among several' => ['fr;q=0.5,de;q=0.9', 'de', 'Willkommen zurück'];
        yield 'English' => ['en-US,en;q=0.9', 'en', 'Welcome back'];
        yield 'another language falls back to English' => ['fr-FR,fr;q=0.9', 'en', 'Welcome back'];
        yield 'no header falls back to English' => [null, 'en', 'Welcome back'];
    }

    #[DataProvider('browserLanguageProvider')]
    public function testTheLoginPageFollowsTheBrowserLanguage(?string $acceptLanguage, string $lang, string $heading): void
    {
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login', [], [], $this->languageHeader($acceptLanguage));

        self::assertResponseIsSuccessful();
        self::assertSame($lang, $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextContains('h1', $heading);
        $response = $client->getResponse();
        self::assertSame($lang, $response->headers->get('Content-Language'));
        self::assertContains('Accept-Language', $response->getVary(), 'a cache must not serve one language for the other');
        self::assertContains('Cookie', $response->getVary(), 'the chosen language comes from a cookie');
    }

    public function testAnUnknownPageIsAnsweredInTheBrowserLanguageToo(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/no-such-page', [], [], $this->languageHeader('de'));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('de', $client->getResponse()->headers->get('Content-Language'));
    }

    public function testTheChoiceOverridesTheBrowserLanguageAndSticks(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $this->chooseLanguage($client, 'de', '/login', 'en-US,en;q=0.9');

        self::assertResponseRedirects('/login');
        $cookie = $client->getCookieJar()->get(LocaleController::COOKIE);
        self::assertInstanceOf(Cookie::class, $cookie);
        self::assertSame('de', $cookie->getValue());
        $header = (string) $client->getResponse()->headers->get('Set-Cookie');
        self::assertStringContainsString('httponly', strtolower($header));
        self::assertStringContainsString('samesite=lax', strtolower($header));

        // The next request has no language choice of its own: German although the browser asks for English
        $crawler = $client->request(Request::METHOD_GET, '/login', [], [], $this->languageHeader('en-US,en;q=0.9'));
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextContains('h1', 'Willkommen zurück');

        // ... and the other way round: English although the browser asks for German
        $this->chooseLanguage($client, 'en', '/login', 'de');
        $crawler = $client->request(Request::METHOD_GET, '/login', [], [], $this->languageHeader('de'));
        self::assertSame('en', $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextContains('h1', 'Welcome back');
    }

    public function testTheNavbarOffersBothLanguagesAsAFormWithoutJavaScript(): void
    {
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login', [], [], $this->languageHeader('de'));

        $form = $crawler->filter('form[action="/language"][method="post"]');
        self::assertCount(1, $form);
        self::assertCount(1, $form->filter('input[name="_csrf_token"]'));
        self::assertSame('/login', $form->filter('input[name="return"]')->attr('value'));
        self::assertCount(2, $form->filter('button[name="_locale"]'));
        self::assertSame('true', $form->filter('button[value="de"]')->attr('aria-current'), 'the current language is marked');
        self::assertNull($form->filter('button[value="en"]')->attr('aria-current'));
        self::assertSame('Deutsch', $form->filter('button[value="de"]')->attr('aria-label'));
    }

    public function testChoosingALanguageFromAnotherOriginChangesNothing(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ORIGIN', 'https://evil.example');

        $client->request(Request::METHOD_POST, '/language', [
            '_locale' => 'de',
            'return' => '/login',
            '_csrf_token' => 'forged',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($client->getCookieJar()->get(LocaleController::COOKIE));
    }

    public function testChoosingALanguageIsNotPossibleByGet(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/language', [
            '_locale' => 'de',
        ]);

        self::assertResponseStatusCodeSame(405);
        self::assertNull($client->getCookieJar()->get(LocaleController::COOKIE));
    }

    public function testAnUnsupportedLanguageCannotBeChosen(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $this->chooseLanguage($client, 'fr', '/login');

        self::assertResponseStatusCodeSame(404);
        self::assertNull($client->getCookieJar()->get(LocaleController::COOKIE));
    }

    public function testAForgedCookieDoesNotSelectALanguageTheAppDoesNotHave(): void
    {
        $client = self::createClient();
        $client->getCookieJar()->set(new Cookie(LocaleController::COOKIE, 'fr'));

        $crawler = $client->request(Request::METHOD_GET, '/login', [], [], $this->languageHeader('de'));

        self::assertSame('de', $crawler->filter('html')->attr('lang'), 'an unknown cookie value is ignored, the browser language counts');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignTargetProvider(): iterable
    {
        yield 'another site' => ['https://evil.example/login'];
        yield 'protocol-relative' => ['//evil.example/login'];
        yield 'backslash trick' => ['/\\evil.example'];
        yield 'no slash' => ['evil.example'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'line break' => ["/login\r\nSet-Cookie: x=y"];
    }

    #[DataProvider('foreignTargetProvider')]
    public function testTheWayBackNeverLeavesTheSite(string $target): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $this->chooseLanguage($client, 'de', $target);

        self::assertResponseRedirects('http://localhost/');
    }

    public function testThePathAndQueryOfThePageAreKeptOnTheWayBack(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $this->chooseLanguage($client, 'de', '/collection?q=abc&page=2');

        self::assertResponseRedirects('/collection?q=abc&page=2');
    }

    private function chooseLanguage(KernelBrowser $client, string $locale, string $return, ?string $acceptLanguage = null): void
    {
        $client->request(Request::METHOD_POST, '/language', [
            '_locale' => $locale,
            'return' => $return,
            '_csrf_token' => $this->token(),
        ], [], $this->languageHeader($acceptLanguage));
    }

    /**
     * @return array<string, string>
     */
    private function languageHeader(?string $acceptLanguage): array
    {
        return $acceptLanguage === null ? [] : [
            'HTTP_ACCEPT_LANGUAGE' => $acceptLanguage,
        ];
    }

    private function token(): string
    {
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        \assert($tokenManager instanceof CsrfTokenManagerInterface);

        return $tokenManager->getToken(LocaleController::CSRF_TOKEN_ID)->getValue();
    }
}
