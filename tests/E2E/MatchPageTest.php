<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Tests\Stub\FixedVectorizer;
use App\User\Entity\User;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Browser E2E test: verifies the user can open the match page, the camera initialises,
 * and a scan triggered via the XState actor produces a visible result in the UI.
 *
 * Requires the `selenium` Docker service to be running.
 */
final class MatchPageTest extends PantherTestCase
{
    private static EntityManagerInterface $em;
    private static DocumentManager $dm;
    private static string $testEmail = 'e2e-test@example.com';
    private static string $testPassword = 'e2epassword';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::bootKernel();
        self::$em = static::getContainer()->get(EntityManagerInterface::class);
        self::$dm = static::getContainer()->get(DocumentManager::class);

        self::tearDownAfterClass(); // ensure clean slate
        self::seedPostgres();
        self::seedMongo();
    }

    public static function tearDownAfterClass(): void
    {
        // Cleanup Postgres
        self::$em->createQuery(
            'DELETE FROM App\User\Entity\User u WHERE u.email = :email'
        )->execute(['email' => self::$testEmail]);

        self::$em->createQuery(
            'DELETE FROM App\Shared\TcgCard\Entity\TcgCard c WHERE c.cardNumber = :num'
        )->execute(['num' => 'E2E-TEST-001']);

        // Cleanup MongoDB
        self::$dm->getDocumentDatabase(TcgCardDocument::class)
            ->selectCollection('tcg_cards')->drop();
        self::$dm->getDocumentDatabase(TcgCardDocument::class)
            ->selectCollection('match_query_results')->drop();

        parent::tearDownAfterClass();
    }

    public function testPageLoadsAndCameraElementsExist(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->assertPageTitleContains('TCG Scanner');

        // Core camera UI elements must exist
        $this->assertSelectorExists('#video');
        $this->assertSelectorExists('#scan-frame');
        $this->assertSelectorExists('#status-indicator');
        $this->assertSelectorExists('#ui-layer');
    }

    public function testCameraInitialisesAndStatusProgresses(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        // Initial status
        $this->assertSelectorTextContains('#status-indicator', 'INITIALISIERE');

        // getUserMedia is called on the HTTPS origin; the profile pref + fake-ui flag
        // auto-grant the permission so the stream resolves without a prompt.
        // Wait up to 5 s for the status to advance past INITIALISIERE.
        $client->getWebDriver()->wait(5)->until(
            static fn ($d) => $d->findElement(\Facebook\WebDriver\WebDriverBy::id('status-indicator'))
                ->getText() !== 'INITIALISIERE...'
        );

        $status = $client->getCrawler()->filter('#status-indicator')->text();
        $this->assertNotSame('INITIALISIERE...', $status);
    }

    public function testScanTriggerProducesMatchResult(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        // Wait for getUserMedia to resolve and background learning to start.
        // Status changes to KALIBRIERE as soon as startLearningBackground() fires.
        $client->getWebDriver()->wait(5)->until(
            static fn ($d) => $d->findElement(\Facebook\WebDriver\WebDriverBy::id('status-indicator'))
                ->getText() === 'KALIBRIERE...'
        );

        // The fake device produces an animated colour-wheel; its inter-frame diffs exceed
        // MOTION_THRESHOLD and would fire CARD_REMOVED mid-scan. Now that getUserMedia and
        // the permission flow have been exercised, replace the live stream with a static
        // canvas so the remaining background learning and the scan itself are stable.
        $client->executeScript(
            'const c = document.createElement("canvas"); c.width = 640; c.height = 480;' .
            'c.getContext("2d").fillRect(0, 0, 640, 480);' .
            'document.getElementById("video").srcObject = c.captureStream(10);'
        );

        // Wait for background learning to complete (BG_LEARN_DURATION = 3 s).
        $client->getWebDriver()->wait(10)->until(
            static fn ($d) => $d->findElement(\Facebook\WebDriver\WebDriverBy::id('status-indicator'))
                ->getText() === 'KARTE IN DEN RAHMEN LEGEN...'
        );

        // Inject SCAN_TICK directly into the XState actor (bypasses camera card-detection).
        // Static frames keep compareFrames() = 0, so CARD_REMOVED never fires mid-scan.
        $client->executeScript("window.tcgActor && window.tcgActor.send({ type: 'SCAN_TICK' })");

        // Wait for the stabilisation delay (1.2 s) + API round trip (up to 5 s)
        try {
            $client->waitFor('#ui-layer.visible', 8);
        } catch (\Facebook\WebDriver\Exception\TimeoutException $e) {
            $postScan = $client->executeScript(
                'return { actorState: window.tcgActor ? window.tcgActor.getSnapshot().value : "NO_ACTOR",' .
                '         status: document.getElementById("status-indicator").innerText,' .
                '         uiVisible: document.querySelector("#ui-layer.visible") !== null };'
            );
            $this->fail(sprintf('ui-layer.visible not found within 8s. Post-scan: %s', json_encode($postScan)));
        }

        // The card name must be populated from the API response
        $displayName = $client->getCrawler()->filter('#display-name')->text();
        $this->assertNotEmpty($displayName, '#display-name must be populated after a successful scan');

        // Score percentage must appear in the info line
        $displayInfo = $client->getCrawler()->filter('#display-info')->text();
        $this->assertStringContainsString('Match:', $displayInfo);
    }

    private function createAuthenticatedClient(): \Symfony\Component\Panther\Client
    {
        $chromeOptions = new ChromeOptions();
        $chromeOptions->addArguments([
            '--use-fake-device-for-media-stream',
            '--use-fake-ui-for-media-capture',
            '--ignore-certificate-errors',
        ]);
        // Pre-grant camera in the Chrome profile. --use-fake-ui-for-media-capture suppresses
        // the permission dialog but in some Chromium builds it does not auto-accept it — the
        // promise hangs indefinitely. Setting the content-setting to 1 (allow) at the profile
        // level bypasses the permission system entirely, making getUserMedia resolve immediately.
        $chromeOptions->setExperimentalOption('prefs', [
            'profile.default_content_setting_values.media_stream_camera' => 1,
        ]);

        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability('acceptInsecureCerts', true);
        $capabilities->setCapability(ChromeOptions::CAPABILITY_W3C, $chromeOptions);

        $client = static::createPantherClient(
            ['browser' => PantherTestCase::SELENIUM],
            [],
            [
                'host' => $_SERVER['PANTHER_WEBDRIVER_URL'] ?? 'http://selenium:4444',
                'capabilities' => $capabilities,
            ],
        );

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Anmelden')->form();
        $form['_username'] = self::$testEmail;
        $form['_password'] = self::$testPassword;
        $client->submit($form);

        // Wait until the browser URL no longer contains '/login'.
        // waitFor('body') or waitForElementToNotContain('title',…) both fire too early
        // (body always exists; title may momentarily be absent during transition).
        // A URL-based check is the only reliable signal that the login redirect completed.
        $client->getWebDriver()->wait(5)->until(
            static fn ($driver) => !str_contains($driver->getCurrentURL(), '/login')
        );

        return $client;
    }

    private static function seedPostgres(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(self::$testEmail);
        $user->setPassword($hasher->hashPassword($user, self::$testPassword));
        $user->setIsVerified(true);
        self::$em->persist($user);

        $card = (new TcgCardEntity())
            ->setName('E2E Test Pikachu')
            ->setCardNumber('E2E-TEST-001')
            ->setRarity('RR')
            ->setFindId('E2E-TEST-001 RR')
            ->setImage('https://example.com/pikachu.jpg');
        self::$em->persist($card);

        self::$em->flush();
    }

    private static function seedMongo(): void
    {
        $db = self::$dm->getDocumentDatabase(TcgCardDocument::class);
        $db->selectCollection('tcg_cards')->drop();
        $db->selectCollection('match_query_results')->drop();

        // Allow Atlas Local to fully process the drop before starting a new index build.
        // Without this, the index may report READY before the new document is indexed.
        sleep(2);

        // Seed BEFORE creating the search index so the document is part of the initial
        // index build and is guaranteed queryable the moment waitForSearchIndexes returns.
        $card = new TcgCardDocument(
            findId: 'E2E-TEST-001 RR',
            summary: 'E2E Test Pikachu card for browser scan test',
            imageUrls: [],
            embeddingVector: FixedVectorizer::vectorData(),
        );
        self::$dm->persist($card);
        self::$dm->flush();
        self::$dm->clear();

        $schemaManager = self::$dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();
        $schemaManager->waitForSearchIndexes([TcgCardDocument::class], 30_000);
    }
}
