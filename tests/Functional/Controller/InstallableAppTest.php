<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The installable app (PWA): the manifest (public/manifest.json), its icons and the links in the layout. What the
 * service worker (public/sw.js) does in a browser is covered by tests/E2E/InstallableAppTest.
 */
#[CoversNothing]
final class InstallableAppTest extends WebTestCase
{
    public function testManifestIsValidAndDescribesAnInstallableApp(): void
    {
        $manifest = $this->manifest();

        self::assertSame('TCG Scanner', $manifest['name'] ?? null);
        self::assertNotSame('', $manifest['short_name'] ?? '');
        self::assertSame('standalone', $manifest['display'] ?? null);
        self::assertSame('/match', $manifest['start_url'] ?? null);
        self::assertSame('/', $manifest['scope'] ?? null);
        self::assertIsString($manifest['theme_color'] ?? null);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $manifest['theme_color']);
        self::assertIsString($manifest['background_color'] ?? null);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $manifest['background_color']);
    }

    public function testManifestHasTheIconsChromeAsksForAndTheyExistWithTheDeclaredSize(): void
    {
        $icons = $this->manifest()['icons'] ?? null;
        self::assertIsArray($icons);

        $purposes = [];
        foreach ($icons as $icon) {
            self::assertIsArray($icon);
            $src = $icon['src'] ?? null;
            self::assertIsString($src);
            self::assertFileExists($this->publicDir() . $src);

            if (($icon['type'] ?? null) !== 'image/png') {
                continue;
            }
            $size = getimagesize($this->publicDir() . $src);
            self::assertIsArray($size, $src . ' is a real image');
            self::assertSame(image_type_to_mime_type(IMAGETYPE_PNG), $size['mime']);
            self::assertSame($icon['sizes'] ?? null, $size[0] . 'x' . $size[1], $src . ' has the declared size');
            $purposes[$src] = $icon['purpose'] ?? 'any';
        }

        self::assertContains('any', $purposes);
        self::assertContains('maskable', $purposes);
        self::assertContains('/icon-192.png', array_keys($purposes));
        self::assertContains('/icon-512.png', array_keys($purposes));
    }

    public function testEveryManifestShortcutOpensARouteOfTheApp(): void
    {
        $shortcuts = $this->manifest()['shortcuts'] ?? [];
        self::assertIsArray($shortcuts);

        $client = self::createClient();
        foreach ($shortcuts as $shortcut) {
            self::assertIsArray($shortcut);
            self::assertIsString($shortcut['url'] ?? null);
            $client->request(Request::METHOD_GET, $shortcut['url']);
            // Signed out: the login page, never a 404
            self::assertResponseRedirects('http://localhost/login');
        }
    }

    public function testLayoutLinksTheManifestAndTheIconsAndSetsTheThemeColour(): void
    {
        $client = self::createClient();
        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertSame('/manifest.json', $crawler->filter('link[rel="manifest"]')->attr('href'));
        self::assertSame('/apple-touch-icon.png', $crawler->filter('link[rel="apple-touch-icon"]')->attr('href'));
        self::assertFileExists($this->publicDir() . '/apple-touch-icon.png');
        self::assertSame($this->manifest()['theme_color'] ?? null, $crawler->filter('meta[name="theme-color"]')->attr('content'));
    }

    public function testBothEntriesRegisterTheServiceWorker(): void
    {
        $root = \dirname(__DIR__, 3);

        self::assertStringContainsString("register('/sw.js'", (string) file_get_contents($root . '/assets/pwa.js'));
        // The scan page loads the "scan" entry only, every other page the "app" entry
        foreach (['app.js', 'scan.js'] as $entry) {
            self::assertStringContainsString("import './pwa.js'", (string) file_get_contents($root . '/assets/' . $entry));
        }
        self::assertFileExists($root . '/public/sw.js');
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $json = file_get_contents($this->publicDir() . '/manifest.json');
        self::assertIsString($json);
        $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        /** @var array<string, mixed> $manifest */
        return $manifest;
    }

    private function publicDir(): string
    {
        return \dirname(__DIR__, 3) . '/public';
    }
}
