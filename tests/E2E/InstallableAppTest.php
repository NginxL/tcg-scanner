<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Browser E2E test of the service worker (public/sw.js): it registers, keeps the app shell and static files only, and
 * never stores anything of /api/, a page or a form post. Runs against the real Caddy of the php container, because the
 * worker's own Content-Security-Policy and Cache-Control come from frankenphp/Caddyfile.
 */
#[CoversNothing]
final class InstallableAppTest extends PantherTestCase
{
    private const string EMAIL = 'e2e-pwa@example.com';

    private const string PASSWORD = 'e2epwapassword';

    private static EntityManagerInterface $em;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        self::$em = $em;
        self::tearDownAfterClass();

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        \assert($hasher instanceof UserPasswordHasherInterface);
        $user = new User();
        $user->setEmail(new Email(self::EMAIL));
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $user->setIsVerified(true);
        self::$em->persist($user);
        self::$em->flush();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$em->getConnection()->executeStatement('DELETE FROM "user" WHERE email = :email', [
            'email' => self::EMAIL,
        ]);

        parent::tearDownAfterClass();
    }

    public function testWorkerRegistersAndKeepsTheAppShellButNothingOfTheApi(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->waitForActiveWorker($client);

        // A page that the worker controls: it makes the requests that must not be kept
        $client->request('GET', '/collection');
        $client->request('GET', '/match?_test=1');
        $this->waitForActiveWorker($client);
        self::assertTrue((bool) $client->executeScript('return navigator.serviceWorker.controller !== null'), 'the worker controls the page');
        $this->inPage($client, <<<'JS'
            await fetch('/api/match', { method: 'POST', body: new Blob(['x'], { type: 'image/jpeg' }) });
            await fetch('/api/match/confirm', { method: 'POST' });
            await fetch('/api/match');
            await fetch('/collection');
            await fetch('/login');
            return true;
            JS);

        $urls = $this->cachedPaths($client);
        self::assertNotSame([], $urls, 'the app shell is kept');
        self::assertContains('/offline.html', $urls);
        foreach ($urls as $path) {
            self::assertTrue(
                str_starts_with($path, '/build/') || \in_array($path, ['/offline.html', '/offline.css', '/icon-192.png', '/favicon.svg'], true),
                $path . ' must not be kept by the service worker',
            );
        }
    }

    public function testNewWorkerDeletesTheCachesOfOlderVersionsAndTheWorkerIsNeverHttpCached(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->waitForActiveWorker($client);

        // A cache of an older version, then the worker starts again (as after a deploy)
        $keys = $this->inPage($client, <<<'JS'
            const cache = await caches.open('shell-v0');
            await cache.put('/old-page', new Response('old'));
            // Another script URL in the same scope: the browser installs it as a new worker, as it does after a deploy
            const registration = await navigator.serviceWorker.register('/sw.js?deploy=2', { scope: '/' });
            const worker = registration.installing ?? registration.waiting ?? registration.active;
            while (worker.state !== 'activated') {
                await new Promise((resolve) => setTimeout(resolve, 100));
            }
            return await caches.keys();
            JS);

        self::assertIsArray($keys);
        self::assertNotContains('shell-v0', $keys, 'the cache of the old version is gone');
        self::assertCount(1, $keys);

        $headers = $this->inPage($client, "const response = await fetch('/sw.js'); return { cache: response.headers.get('cache-control'), status: response.status };");
        self::assertSame([
            'cache' => 'no-cache',
            'status' => 200,
        ], $headers, 'a new deploy is picked up: the worker is revalidated on every start');
    }

    /**
     * What Chrome itself decides: no installability error (manifest, icons, secure context, worker with a fetch handler),
     * the same check that Lighthouse's "installable" audit and the Android install prompt rely on.
     */
    public function testChromeFindsNoInstallabilityError(): void
    {
        // Chrome does not trust the internal CA of Caddy in the test browser ("not-from-secure-origin"), so this test
        // opens the plain-HTTP address of the same server and tells Chrome to treat that origin as secure.
        $client = $this->createAuthenticatedClient('http://php');
        $client->request('GET', 'http://php/match?_test=1');
        $this->waitForActiveWorker($client);
        $client->request('GET', 'http://php/match?_test=1');

        $errors = $this->devTools($client, 'Page.getInstallabilityErrors');
        self::assertSame([], $errors['installabilityErrors'] ?? null, 'Chrome reports no reason why the app cannot be installed');

        $manifest = $this->devTools($client, 'Page.getAppManifest');
        self::assertSame([], $manifest['errors'] ?? null, 'Chrome parses the manifest without a warning');
        self::assertIsString($manifest['url'] ?? null);
        self::assertStringEndsWith('/manifest.json', $manifest['url']);
        self::assertIsString($manifest['data'] ?? null);
        self::assertStringContainsString('"standalone"', $manifest['data']);

        $screenshot = getenv('PWA_SCREENSHOT');
        if (\is_string($screenshot) && $screenshot !== '') {
            $client->takeScreenshot($screenshot);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function devTools(Client $client, string $command): array
    {
        $driver = $client->getWebDriver();
        \assert($driver instanceof RemoteWebDriver);
        $result = $driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => $command,
            'params' => new \stdClass(),
        ]);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }

    private function waitForActiveWorker(Client $client): void
    {
        $client->getWebDriver()->wait(20)->until(
            static fn (RemoteWebDriver $driver): bool => (bool) $driver->executeAsyncScript(
                'const done = arguments[arguments.length - 1];'
                . 'navigator.serviceWorker.getRegistration().then((r) => done(r !== undefined && r.active !== null));'
            )
        );
    }

    /**
     * @return list<string> paths of everything in every cache
     */
    private function cachedPaths(Client $client): array
    {
        $paths = $this->inPage($client, <<<'JS'
            const paths = [];
            for (const name of await caches.keys()) {
                for (const request of await (await caches.open(name)).keys()) {
                    paths.push(new URL(request.url).pathname);
                }
            }
            return paths;
            JS);
        self::assertIsArray($paths);

        return array_values(array_filter($paths, \is_string(...)));
    }

    /**
     * Runs the body of an async function in the page and returns what it returns.
     */
    private function inPage(Client $client, string $body): mixed
    {
        $driver = $client->getWebDriver();
        \assert($driver instanceof RemoteWebDriver);
        $driver->manage()->timeouts()->setScriptTimeout(30);

        return $driver->executeAsyncScript(
            'const done = arguments[arguments.length - 1];'
            . '(async () => {' . $body . '})().then(done, (error) => done({ error: String(error) }));'
        );
    }

    private function createAuthenticatedClient(string $baseUrl = ''): Client
    {
        $chromeOptions = new ChromeOptions();
        $chromeOptions->addArguments(['--ignore-certificate-errors']);
        if ($baseUrl !== '') {
            $chromeOptions->addArguments(['--unsafely-treat-insecure-origin-as-secure=' . $baseUrl]);
        }
        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability('acceptInsecureCerts', true);
        $capabilities->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);

        $client = self::createPantherClient(
            [
                'browser' => PantherTestCase::SELENIUM,
            ],
            [],
            [
                'host' => $_SERVER['PANTHER_WEBDRIVER_URL'] ?? 'http://selenium:4444',
                'capabilities' => $capabilities,
            ],
        );

        $crawler = $client->request('GET', $baseUrl . '/login');
        $form = $crawler->selectButton('Log in')->form();
        $form['_username'] = self::EMAIL;
        $form['_password'] = self::PASSWORD;
        $client->submit($form);
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $driver): bool => ! str_contains($driver->getCurrentURL(), '/login')
        );

        return $client;
    }
}
