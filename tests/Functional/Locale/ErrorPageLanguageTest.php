<?php

declare(strict_types=1);

namespace App\Tests\Functional\Locale;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Twig\Environment;

/**
 * The error page of the production environment (templates/bundles/TwigBundle/Exception/error.html.twig) is standalone,
 * so it is rendered here directly, in the language of the request.
 */
final class ErrorPageLanguageTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, int, string, string, string, string}>
     */
    public static function languageProvider(): iterable
    {
        yield 'German 404' => ['de', 404, 'Not Found', 'Nicht gefunden', 'Zurück zur Startseite', '404 Nicht gefunden · TCG Scanner'];
        yield 'English 404' => ['en', 404, 'Not Found', 'Not Found', 'Back to the start page', '404 Not Found · TCG Scanner'];
        yield 'German 500' => ['de', 500, 'Internal Server Error', 'Interner Serverfehler', 'Zurück zur Startseite', '500 Interner Serverfehler · TCG Scanner'];
        yield 'a status without a translation keeps the text of Symfony' => ['de', 418, "I'm a teapot", "I'm a teapot", 'Zurück zur Startseite', "418 I'm a teapot · TCG Scanner"];
    }

    #[DataProvider('languageProvider')]
    public function testTheErrorPageSpeaksTheLanguageOfTheRequest(string $locale, int $status, string $statusText, string $expectedText, string $expectedLink, string $expectedTitle): void
    {
        $html = $this->render($locale, $status, $statusText);

        self::assertStringContainsString('<html lang="' . $locale . '"', $html);
        self::assertStringContainsString('<title>' . htmlspecialchars($expectedTitle, \ENT_QUOTES) . '</title>', $html);
        self::assertMatchesRegularExpression('#<p class="text-lg">\s*' . preg_quote(htmlspecialchars($expectedText, \ENT_QUOTES), '#') . '\s*</p>#', $html);
        self::assertStringContainsString($expectedLink, $html);
    }

    public function testTheErrorPageWorksWithoutARequest(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        \assert($twig instanceof Environment);

        $html = $twig->render('@Twig/Exception/error.html.twig', [
            'status_code' => 404,
            'status_text' => 'Not Found',
        ]);

        self::assertStringContainsString('<html lang="en"', $html);
        self::assertStringContainsString('Back to the start page', $html);
    }

    private function render(string $locale, int $status, string $statusText): string
    {
        self::bootKernel();
        $request = Request::create('/');
        $request->setLocale($locale);
        $requestStack = self::getContainer()->get(RequestStack::class);
        \assert($requestStack instanceof RequestStack);
        $requestStack->push($request);
        // The framework does this when a request starts (LocaleAwareListener)
        $translator = self::getContainer()->get('translator');
        \assert($translator instanceof LocaleAwareInterface);
        $translator->setLocale($locale);
        $twig = self::getContainer()->get(Environment::class);
        \assert($twig instanceof Environment);

        return $twig->render('@Twig/Exception/error.html.twig', [
            'status_code' => $status,
            'status_text' => $statusText,
        ]);
    }
}
