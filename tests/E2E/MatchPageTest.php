<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Stub\FixedVectorizer;
use App\Tests\Support\Sql;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use PHPUnit\Framework\Attributes\DataProvider;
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
        self::$em = self::getContainer()->get(EntityManagerInterface::class);
        self::$dm = self::getContainer()->get(DocumentManager::class);

        self::tearDownAfterClass(); // ensure clean slate
        self::seedPostgres();
        self::seedMongo();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        // Cleanup Postgres
        self::$em->createQuery(
            'DELETE FROM App\User\Entity\User u WHERE u.email = :email'
        )->execute([
            'email' => self::$testEmail,
        ]);

        self::$em->createQuery(
            'DELETE FROM App\Shared\TcgCard\Entity\TcgCard c WHERE c.cardNumber = :num'
        )->execute([
            'num' => 'E2E-TEST-001',
        ]);

        // Cleanup MongoDB
        self::$dm->getDocumentDatabase(TcgCardDocument::class)
            ->selectCollection('tcg_cards')->drop();

        parent::tearDownAfterClass();
    }

    public function testPageLoadsAndCameraElementsExist(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        self::assertPageTitleContains('TCG Scanner');

        // Core camera UI elements must exist
        self::assertSelectorExists('#video');
        self::assertSelectorExists('#scan-frame');
        self::assertSelectorExists('#status-indicator');
        self::assertSelectorExists('#ui-layer');
    }

    /**
     * A German browser gets the scan page in German: the texts that the script writes into the status line come from the
     * translations handed over by the template.
     */
    public function testScanPageShowsGermanStatusTextsForAGermanBrowser(): void
    {
        $client = $this->createAuthenticatedClient('de');
        $client->request('GET', '/match?_test=1');

        self::assertSame('de', $client->executeScript('return document.documentElement.lang'));
        $this->waitForReadyState($client, german: true);

        $client->executeScript("window.tcgActor && window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->waitForElementToContain('#status-indicator', 'KARTE GEFUNDEN', 8);

        $info = $client->executeScript("return document.getElementById('display-info').textContent");
        assert(is_string($info));
        self::assertStringContainsString('Bestätigt', $info);
        self::assertStringNotContainsString('Confirmed', $info);
        $undo = $client->executeScript("return document.getElementById('undo-btn').textContent");
        assert(is_string($undo));
        self::assertSame('Rückgängig', trim($undo));
    }

    public function testGermanNoMatchLabelIsShownForAnUnrecognisedCard(): void
    {
        $client = $this->createAuthenticatedClient('de');
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client, german: true);

        $client->executeScript(
            'window.fetch = () => Promise.resolve(new Response(JSON.stringify({ candidates: [] }),' .
            ' { status: 200, headers: { "Content-Type": "application/json" } }));'
        );
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        $crawler = $client->waitForElementToContain('#status-indicator', 'KEIN TREFFER', 8);
        self::assertStringContainsString('KEIN TREFFER', $crawler->filter('#status-indicator')->text());
    }

    public function testCameraInitialisesAndStatusProgresses(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        // The server-rendered initial status ("INITIALIZING...") is not asserted here: with the bundled
        // state machine the camera can be ready before the first WebDriver read, which made that check racy.

        // getUserMedia is called on the HTTPS origin; the profile pref + fake-ui flag
        // auto-grant the permission so the stream resolves without a prompt.
        // Wait up to 5 s for the status to advance past INITIALIZING.
        $client->getWebDriver()->wait(5)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() !== 'INITIALIZING...'
        );

        $status = $client->getCrawler()->filter('#status-indicator')->text();
        self::assertNotSame('INITIALIZING...', $status);
    }

    public function testScanTriggerProducesMatchResult(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Inject SCAN_TICK directly into the XState actor (bypasses camera card-detection).
        // Static frames keep compareFrames() = 0, so CARD_REMOVED never fires mid-scan.
        $client->executeScript("window.tcgActor && window.tcgActor.send({ type: 'SCAN_TICK' })");

        // Wait for the stabilisation delay (1.2 s) + API round trip (up to 5 s)
        $this->waitForMatchResult($client);

        // Read via JavaScript textContent — not via WebDriver getText() — because #display-name
        // lives inside #ui-layer which uses an opacity:0→1 CSS transition (0.3 s).  Chrome's
        // WebDriver getText() consults the accessibility tree and returns "" for elements whose
        // computed ancestor opacity is still close to 0, even after showResult() has run.
        // textContent is a raw DOM property and is always correct regardless of CSS visibility.
        $displayNameRaw = $client->executeScript("return document.getElementById('display-name').textContent");
        assert(is_string($displayNameRaw));
        $displayName = trim($displayNameRaw);
        self::assertNotEmpty($displayName, '#display-name must be populated after a successful scan');

        // Confirm text must appear in the info line (score is shown at confirm time, not scan time)
        $displayInfoRaw = $client->executeScript("return document.getElementById('display-info').textContent");
        assert(is_string($displayInfoRaw));
        $displayInfo = trim($displayInfoRaw);
        self::assertStringContainsString('Confirmed', $displayInfo);
    }

    // --- Phase 2: API error and low-score paths ---

    public function testApiErrorResetsToIdleState(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Override fetch to return a 500 so the XState onError handler fires.
        $client->executeScript(
            'window.fetch = () => Promise.resolve(new Response("", { status: 500 }));'
        );

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        // After stabilise delay (1.2 s) + error propagation the machine returns to idle.
        // idle.entry calls resetUI() → startLearningBackground() → status = "CALIBRATING..."
        // We wait up to 5 s for the machine to leave the scanning state.
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $d): bool => ! in_array(
                $d->findElement(WebDriverBy::id('status-indicator'))->getText(), // @phpstan-ignore shipmonk.checkedExceptionInCallable
                ['HOLD STILL...', 'MATCHING...'],
                true
            )
        );

        // The result overlay must never have appeared.
        $uiVisible = $client->executeScript(
            'return document.querySelector("#ui-layer.visible") !== null'
        );
        self::assertFalse($uiVisible, '#ui-layer must not be visible after a 500 API error');
    }

    public function testLowScoreDoesNotShowResult(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Return an empty candidates array — no match above threshold.
        // The doScan actor throws "No match" → onError → back to idle, no #ui-layer.
        $client->executeScript(
            'window.fetch = () => Promise.resolve(new Response(' .
            '    JSON.stringify({ candidates: [] }),' .
            '    { status: 200, headers: { "Content-Type": "application/json" } }' .
            '));'
        );

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        // Wait for the machine to exit the scanning states.
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $d): bool => ! in_array(
                $d->findElement(WebDriverBy::id('status-indicator'))->getText(), // @phpstan-ignore shipmonk.checkedExceptionInCallable
                ['HOLD STILL...', 'MATCHING...'],
                true
            )
        );

        $uiVisible = $client->executeScript(
            'return document.querySelector("#ui-layer.visible") !== null'
        );
        self::assertFalse($uiVisible, '#ui-layer must not be visible when score is below threshold');
    }

    public function testMenuLinksLeadToTheOtherPages(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        self::assertSelectorExists('#scan-menu a[href="/collection"]');
        self::assertSelectorExists('#scan-menu a[href="/browse"]');
        self::assertSelectorExists('#scan-menu form[action="/logout"][method="post"] button');
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function failedScans(): iterable
    {
        yield 'server error' => ['{"error":"The recognition service is unavailable"}', 502, 'SERVICE ERROR'];
        yield 'rate limit' => ['{"error":"Rate limit exceeded"}', 429, 'TOO MANY REQUESTS'];
        yield 'no candidates' => ['{"candidates":[]}', 200, 'NO MATCH'];
    }

    #[DataProvider('failedScans')]
    public function testFailedScanShowsAMessageBeforeReturningToIdle(string $body, int $status, string $expectedLabel): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        $client->executeScript(
            'window.fetch = () => Promise.resolve(new Response(' . json_encode($body, JSON_THROW_ON_ERROR) . ',' .
            ' { status: ' . $status . ', headers: { "Content-Type": "application/json" } }));'
        );
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        $crawler = $client->waitForElementToContain('#status-indicator', $expectedLabel, 8);
        self::assertStringContainsString($expectedLabel, $crawler->filter('#status-indicator')->text());

        // After the message the scanner calibrates again. An unrecognised card first has to leave the frame ("REMOVE CARD",
        // the static test picture counts as gone at the next presence check).
        $client->getWebDriver()->wait(10)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CALIBRATING...'
        );
    }

    public function testUsedUpDailyBudgetShowsALastingMessageAndStopsScanning(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        $client->executeScript(
            'window.scanRequests = 0;' .
            'window.fetch = () => { window.scanRequests++; return Promise.resolve(new Response(' .
            json_encode('{"error":"The daily recognition budget is used up"}', JSON_THROW_ON_ERROR) .
            ', { status: 503, headers: { "Content-Type": "application/json", "Retry-After": "3600" } })); };'
        );
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        $crawler = $client->waitForElementToContain('#status-indicator', 'DAILY LIMIT REACHED', 8);
        self::assertStringContainsString('DAILY LIMIT REACHED', $crawler->filter('#status-indicator')->text());

        // Longer than the error display time: the message stays, and further ticks send nothing
        sleep(4);
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' }); window.tcgActor.send({ type: 'CARD_REMOVED' })");
        sleep(1);
        self::assertStringContainsString('DAILY LIMIT REACHED', $client->getCrawler()->filter('#status-indicator')->text());
        self::assertSame(1, $client->executeScript('return window.scanRequests'));
    }

    public function testNetworkFailureShowsServiceError(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        $client->executeScript('window.fetch = () => Promise.reject(new TypeError("Failed to fetch"));');
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        $crawler = $client->waitForElementToContain('#status-indicator', 'SERVICE ERROR', 8);
        self::assertStringContainsString('SERVICE ERROR', $crawler->filter('#status-indicator')->text());
    }

    public function testExpiredSessionSendsTheBrowserToTheLoginPage(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        $client->executeScript('window.fetch = () => Promise.resolve(new Response("", { status: 401 }));');
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        $client->getWebDriver()->wait(8)->until(
            static fn (RemoteWebDriver $d): bool => str_ends_with((string) parse_url($d->getCurrentURL(), PHP_URL_PATH), '/login')
        );
        self::assertSelectorExists('input[name="_password"]');
    }

    // --- Phase 3: CARD_REMOVED mid-scan ---

    public function testCardRemovedDuringStabilizingResetsToIdle(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Fire SCAN_TICK to enter stabilizing, then immediately fire CARD_REMOVED
        // before the 1.2 s stabilise delay expires — machine must go back to idle.
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->executeScript("window.tcgActor.send({ type: 'CARD_REMOVED' })");

        // Machine should now be idle (resetUI → startLearningBackground → CALIBRATING...).
        // Give it up to 3 s to settle.
        $client->getWebDriver()->wait(3)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CALIBRATING...'
        );

        $uiVisible = $client->executeScript(
            'return document.querySelector("#ui-layer.visible") !== null'
        );
        self::assertFalse($uiVisible, '#ui-layer must not be visible after CARD_REMOVED during stabilizing');
    }

    public function testCardRemovedDuringScanningResetsToIdle(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Stub fetch with a never-resolving promise so the machine stays in scanning state
        // long enough for us to fire CARD_REMOVED.
        $client->executeScript(
            'window.fetch = () => new Promise(() => {});'
        );

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        // Wait for the stabilise delay (1.2 s) so the machine reaches the scanning state.
        $client->getWebDriver()->wait(3)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'MATCHING...'
        );

        // Now fire CARD_REMOVED — machine transitions idle → resetUI → CALIBRATING...
        $client->executeScript("window.tcgActor.send({ type: 'CARD_REMOVED' })");

        $client->getWebDriver()->wait(3)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CALIBRATING...'
        );

        $uiVisible = $client->executeScript(
            'return document.querySelector("#ui-layer.visible") !== null'
        );
        self::assertFalse($uiVisible, '#ui-layer must not be visible after CARD_REMOVED during scanning');
    }

    // --- Phase 5: Second-scan sequence ---

    public function testSecondScanAfterConfirmedMatchWorks(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // ---- First scan ----
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $this->waitForMatchResult($client);

        // Machine is now in `success` state; the progress bar animation will send
        // CONFIRMED after CONFIRM_TIME (2500 ms), then after CONFIRMED_RESET (3000 ms)
        // the machine resets to idle and startLearningBackground() fires again.
        // After the reset the machine waits for the card to leave (REMOVE CARD); the static picture is the background, so the
        // next presence check (1.8 s) lets it go on. Total wait budget: 2.5 + 3 + 1.8 = 7.3 s → use 15 s timeout.
        $client->getWebDriver()->wait(15)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CALIBRATING...'
        );

        // ---- Second scan ----
        // Wait for background re-learning to complete before firing the second SCAN_TICK.
        $client->getWebDriver()->wait(10)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'PLACE CARD IN FRAME...'
        );

        // Hide the first result overlay so we can reliably detect the second appearance.
        $client->executeScript(
            'document.getElementById("ui-layer").classList.remove("visible");'
        );

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $this->waitForMatchResult($client);

        $displayNameRaw2 = $client->executeScript("return document.getElementById('display-name').textContent");
        assert(is_string($displayNameRaw2));
        $displayName = trim($displayNameRaw2);
        self::assertNotEmpty($displayName, '#display-name must be populated on second scan');

        $displayInfoRaw2 = $client->executeScript("return document.getElementById('display-info').textContent");
        assert(is_string($displayInfoRaw2));
        $displayInfo = trim($displayInfoRaw2);
        self::assertStringContainsString('Confirmed', $displayInfo);

        // Every confirmed scan counts: one entry for the card, with at least the two copies of the scans above. The
        // page may add more on its own: the fake camera keeps the card in view, and the page scans it again after
        // CONFIRMED_RESET.
        self::$em->clear();
        $user = self::$em->getRepository(User::class)->findOneBy([
            'email' => self::$testEmail,
        ]);
        self::assertNotNull($user);
        $copies = self::$em->getConnection()->fetchFirstColumn(
            'SELECT quantity FROM user_tcg_card WHERE user_id = :user',
            [
                'user' => $user->getId(),
            ],
        );
        self::assertCount(1, $copies, 'The card is one collection entry, not one row per scan');
        self::assertGreaterThanOrEqual(2, Sql::int($copies[0]), 'Each of the two scans added a copy');
    }

    // --- Wait for removal: a handled card that stays in the frame is not scanned again ---

    public function testCardThatStaysInFrameIsNotScannedAgain(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);

        $this->countMatchRequests($client);
        // A card appears: the picture differs from the learned (black) background. The scanner finds it by itself.
        $this->showPicture($client, 'white');
        $this->waitForMatchResult($client, 15);
        $client->waitForElementToContain('#status-indicator', 'REMOVE CARD', 15);

        // Longer than CONFIRMED_RESET + SCAN_INTERVAL + STABILIZE_DELAY (3 + 1.8 + 1.2 s): the old behaviour would
        // have started the next scan by now
        sleep(8);

        self::assertSame('REMOVE CARD', $client->getCrawler()->filter('#status-indicator')->text());
        self::assertSame(1, $client->executeScript('return window.matchRequests'), 'the card must be scanned once');
    }

    public function testNextScanStartsAfterTheCardWasRemoved(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);

        $this->countMatchRequests($client);
        $this->showPicture($client, 'white');
        $this->waitForMatchResult($client, 15);
        $client->waitForElementToContain('#status-indicator', 'REMOVE CARD', 15);

        // The card is taken away: the scanner calibrates again and waits for the next card
        $this->showPicture($client, 'black');
        $client->getWebDriver()->wait(15)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'PLACE CARD IN FRAME...'
        );
        self::assertSame(1, $client->executeScript('return window.matchRequests'));

        $this->showPicture($client, 'white');
        $client->getWebDriver()->wait(15)->until(
            static fn (RemoteWebDriver $d): bool => $d->executeScript('return window.matchRequests') === 2
        );
    }

    // --- Phase 6: Multi-candidate choice UI ---

    public function testChoiceUIAppearsWhenMultipleCandidates(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');

        $this->waitForReadyState($client);

        // Mock /api/match to return two candidates (cards only differ by rarity).
        // /api/match/confirm is NOT mocked — the first candidate (RR) is seeded in Postgres,
        // so tapping it calls the real confirm endpoint and writes to the collection.
        $client->executeScript(
            'const realFetch = window.fetch;' .
            'window.fetch = (url, opts) => {' .
            '    if (typeof url === "string" && url.includes("/api/match") && !url.includes("/confirm")) {' .
            '        return Promise.resolve(new Response(' .
            '            JSON.stringify({ candidates: [' .
            '                { score: 0.95, tcgCard: { name: "E2E Test Cinder Fox", findId: "E2E-TEST-001 RR" } },' .
            '                { score: 0.91, tcgCard: { name: "E2E Test Cinder Fox R", findId: "E2E-TEST-001 R" } }' .
            '            ] }),' .
            '            { status: 200, headers: { "Content-Type": "application/json" } }' .
            '        ));' .
            '    }' .
            '    return realFetch(url, opts);' .
            '};'
        );

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");

        // Wait for the choice list to appear (stabilise delay 1.2 s + guard evaluation).
        $client->waitFor('#choices-list.visible', 5);

        // Status indicator must reflect the choosing state.
        $status = $client->getCrawler()->filter('#status-indicator')->text();
        self::assertSame('SELECT CARD...', $status);

        // Both candidate buttons must be rendered.
        $buttons = $client->getCrawler()->filter('#choices-list .choice-btn');
        self::assertCount(2, $buttons, '#choices-list must render one button per candidate');

        // The first button must show the first candidate's name and score.
        $firstButtonText = $buttons->first()->text();
        self::assertStringContainsString('E2E Test Cinder Fox', $firstButtonText);
        self::assertStringContainsString('95%', $firstButtonText);

        // Tap the first button (RR — seeded in Postgres, confirm endpoint will succeed).
        $buttons->first()->click();

        // After confirming, machine enters success: showResult sets status + populates card display.
        $client->getWebDriver()->wait(8)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CARD FOUND - HOLD...'
        );

        $displayName = $client->getCrawler()->filter('#display-name')->text();
        self::assertSame('E2E Test Cinder Fox', $displayName, '#display-name must show the chosen card');

        $displayInfo = $client->getCrawler()->filter('#display-info')->text();
        self::assertStringContainsString('Confirmed', $displayInfo);
    }

    // --- Not sure: the server says autoSave false, the page asks instead of saving ---

    public function testAMatchThatIsNotClearIsOnlySavedAfterTheTap(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->answerMatchWith($client, [[
            'score' => 0.88,
            'name' => 'E2E Test Cinder Fox',
            'findId' => 'E2E-TEST-001 RR',
        ]], false);
        $before = $this->copiesOfTheTestCard();

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->waitFor('#choices-list.visible', 8);

        self::assertSame('IS THIS YOUR CARD?', $client->getCrawler()->filter('#status-indicator')->text());
        $buttons = $client->getCrawler()->filter('#choices-list .choice-btn');
        self::assertCount(1, $buttons, 'the single candidate is shown as the question');
        self::assertStringContainsString('E2E Test Cinder Fox', $buttons->text());
        self::assertStringContainsString('88%', $buttons->text());
        self::assertTrue($client->executeScript('return document.getElementById("retry-btn").getClientRects().length > 0'), '"Try again" is offered');
        // Nothing is saved while the question is open (longer than the progress bar and the stabilising delay)
        sleep(4);
        self::assertSame(0, $client->executeScript('return window.confirmRequests'), 'no confirm request before the tap');
        self::assertSame($before, $this->copiesOfTheTestCard(), 'the collection is unchanged before the tap');

        $buttons->click();
        $client->getWebDriver()->wait(8)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CARD FOUND - HOLD...'
        );
        self::assertSame(1, $client->executeScript('return window.confirmRequests'));
        self::assertSame($before + 1, $this->copiesOfTheTestCard(), 'the tap saved one copy');
    }

    public function testTryAgainSavesNothingAndWaitsForTheCardToLeave(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->answerMatchWith($client, [[
            'score' => 0.88,
            'name' => 'E2E Test Cinder Fox',
            'findId' => 'E2E-TEST-001 RR',
        ]], false);
        $before = $this->copiesOfTheTestCard();

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->waitFor('#choices-list.visible', 8);
        $client->findElement(WebDriverBy::id('retry-btn'))->click();

        // The camera still sees the card: it must leave before the next scan, or the same picture would be sent again
        $client->waitForElementToContain('#status-indicator', 'REMOVE CARD', 8);
        self::assertFalse($client->executeScript('return document.getElementById("retry-btn").getClientRects().length > 0'), 'the question is gone');
        self::assertSame(0, $client->executeScript('return window.confirmRequests'));
        self::assertSame($before, $this->copiesOfTheTestCard());
    }

    public function testSeveralCandidatesWithoutAClearWinnerOfferAllOfThem(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->answerMatchWith($client, [
            [
                'score' => 0.97,
                'name' => 'E2E Test Cinder Fox',
                'findId' => 'E2E-TEST-001 RR',
            ],
            [
                'score' => 0.96,
                'name' => 'E2E Test Cinder Fox R',
                'findId' => 'E2E-TEST-001 R',
            ],
        ], false);

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->waitFor('#choices-list.visible', 8);

        self::assertSame('SELECT CARD...', $client->getCrawler()->filter('#status-indicator')->text());
        self::assertCount(2, $client->getCrawler()->filter('#choices-list .choice-btn'));
        self::assertTrue($client->executeScript('return document.getElementById("retry-btn").getClientRects().length > 0'));
    }

    public function testAClearMatchIsSavedOnItsOwnWhenTheServerSaysSo(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->answerMatchWith($client, [
            [
                'score' => 0.97,
                'name' => 'E2E Test Cinder Fox',
                'findId' => 'E2E-TEST-001 RR',
            ],
            [
                'score' => 0.86,
                'name' => 'E2E Test Cinder Fox R',
                'findId' => 'E2E-TEST-001 R',
            ],
        ], true);
        $before = $this->copiesOfTheTestCard();

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $this->waitForMatchResult($client);

        // Two candidates, but the first is clear: no question, the first one is saved
        self::assertSame($before + 1, $this->copiesOfTheTestCard());
        self::assertSame('E2E Test Cinder Fox', $client->getCrawler()->filter('#display-name')->text());
        self::assertFalse($client->executeScript('return document.getElementById("choices-list").classList.contains("visible")'));
    }

    public function testFullScanFlowRaisesNoContentSecurityPolicyViolation(): void
    {
        $client = $this->createAuthenticatedClient();
        // Forget what the login pages logged: only the scan page is under test
        $client->getWebDriver()->manage()->getLog('browser');

        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);

        // The whole flow: scan, match, confirm (real API), progress bar, saved, back to idle
        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $this->waitForMatchResult($client);
        $client->waitForElementToContain('#status-indicator', 'SAVED', 10);
        $client->getWebDriver()->wait(10)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'CALIBRATING...'
        );

        // The browser logs "Refused to ..." for every blocked script, style, image or request. A policy that allows
        // everything would pass this test too, which is why ContentSecurityPolicyTest checks the header itself.
        $violations = $this->consoleViolations($client);
        self::assertSame([], $violations, 'The scan page must not violate its Content-Security-Policy');

        // And the page really runs under the policy
        $headers = $client->executeScript(
            'return fetch(location.href, { credentials: "same-origin" }).then(r => r.headers.get("Content-Security-Policy"))'
        );
        self::assertIsString($headers);
        self::assertStringContainsString("script-src 'self'", $headers);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesWithTheAppScript(): iterable
    {
        yield 'card browser' => ['/browse'];
        yield 'collection' => ['/collection'];
    }

    #[DataProvider('pagesWithTheAppScript')]
    public function testAppScriptRunsWithoutContentSecurityPolicyViolation(string $path): void
    {
        $client = $this->createAuthenticatedClient();
        $client->getWebDriver()->manage()->getLog('browser');

        $client->request('GET', $path);
        $client->getWebDriver()->wait(10)->until(
            static fn (RemoteWebDriver $d): bool => $d->executeScript('return typeof window.Turbo === "object"') === true
        );
        // Turbo creates its progress bar style when it starts; the nonce of the policy must allow exactly that
        sleep(1);

        $violations = $this->consoleViolations($client);
        self::assertSame([], $violations, $path . ' must run its scripts without violating the Content-Security-Policy');
    }

    private function copiesOfTheTestCard(): int
    {
        self::$em->clear();

        return Sql::int(self::$em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM user_tcg_card WHERE user_id = (SELECT id FROM "user" WHERE email = :email)',
            [
                'email' => self::$testEmail,
            ],
        ));
    }

    /**
     * Answers POST /api/match with the given candidates and the given decision, and counts the confirm calls in
     * window.confirmRequests; everything else goes to the server.
     *
     * @param list<array{score: float, name: string, findId: string}> $cards
     */
    private function answerMatchWith(\Symfony\Component\Panther\Client $client, array $cards, bool $autoSave): void
    {
        $candidates = array_map(static fn (array $card): array => [
            'score' => $card['score'],
            'tcgCard' => [
                'name' => $card['name'],
                'findId' => $card['findId'],
            ],
        ], $cards);
        $body = json_encode([
            'candidates' => $candidates,
            'autoSave' => $autoSave,
        ], JSON_THROW_ON_ERROR);
        $client->executeScript(
            'window.confirmRequests = 0; const realFetch = window.fetch.bind(window);' .
            'window.fetch = (url, opts) => {' .
            '    if (typeof url === "string" && url.endsWith("/api/match")) {' .
            '        return Promise.resolve(new Response(JSON.stringify(' . $body . '),' .
            '            { status: 200, headers: { "Content-Type": "application/json" } }));' .
            '    }' .
            '    if (typeof url === "string" && url.endsWith("/api/match/confirm")) { window.confirmRequests++; }' .
            '    return realFetch(url, opts);' .
            '};'
        );
    }

    /**
     * Console messages that say a script, style or request was blocked (or a script crashed). Reading the log empties it.
     *
     * @return list<string>
     */
    private function consoleViolations(\Symfony\Component\Panther\Client $client): array
    {
        $violations = [];
        foreach ($client->getWebDriver()->manage()->getLog('browser') as $entry) {
            $message = is_array($entry) && is_string($entry['message'] ?? null) ? $entry['message'] : '';
            if (str_contains($message, 'Content Security Policy') || str_contains($message, 'Refused to') || str_contains($message, 'Uncaught')) {
                $violations[] = $message;
            }
        }

        return $violations;
    }

    /**
     * Counts the POST /api/match calls (not the confirm calls) in window.matchRequests.
     */
    private function countMatchRequests(\Symfony\Component\Panther\Client $client): void
    {
        $client->executeScript(
            'window.matchRequests = 0; const realFetch = window.fetch.bind(window);' .
            'window.fetch = (url, opts) => {' .
            '    if (typeof url === "string" && url.endsWith("/api/match")) { window.matchRequests++; }' .
            '    return realFetch(url, opts);' .
            '};'
        );
    }

    /**
     * Replaces the camera picture by a plain canvas: black is the learned background, white is "a card in the frame".
     */
    private function showPicture(\Symfony\Component\Panther\Client $client, string $colour): void
    {
        $client->executeScript(
            'const c = document.createElement("canvas"); c.width = 640; c.height = 480;' .
            'const x = c.getContext("2d"); x.fillStyle = ' . json_encode($colour, JSON_THROW_ON_ERROR) . '; x.fillRect(0, 0, 640, 480);' .
            'document.getElementById("video").srcObject = c.captureStream(10);'
        );
    }

    /**
     * Navigate to /match?_test=1, wait for getUserMedia, inject a static canvas to
     * prevent CARD_REMOVED false-positives from the animated fake camera, and wait
     * for background learning to complete. After this call the machine is in `idle`
     * with status "PLACE CARD IN FRAME..." — ready to receive SCAN_TICK.
     */
    private function waitForReadyState(\Symfony\Component\Panther\Client $client, bool $german = false): void
    {
        [$calibrating, $ready] = $german ? ['KALIBRIERT ...', 'KARTE INS BILD LEGEN ...'] : ['CALIBRATING...', 'PLACE CARD IN FRAME...'];
        // Wait for getUserMedia to resolve and background learning to start. Starting the fake
        // camera can take well over 5 s on a loaded CI runner, and calibration lasts only 3 s, so
        // a slow poll may first see the status after calibration: accept both states.
        $client->getWebDriver()->wait(20)->until(
            static fn (RemoteWebDriver $d): bool => in_array(
                $d->findElement(WebDriverBy::id('status-indicator'))->getText(), // @phpstan-ignore shipmonk.checkedExceptionInCallable
                [$calibrating, $ready],
                true
            )
        );

        // Replace the animated fake-camera stream with a static canvas so that
        // compareFrames() always returns 0 and never fires CARD_REMOVED mid-scan.
        $client->executeScript(
            'const c = document.createElement("canvas"); c.width = 640; c.height = 480;' .
            'c.getContext("2d").fillRect(0, 0, 640, 480);' .
            'document.getElementById("video").srcObject = c.captureStream(10);'
        );

        // Wait for background learning to complete (BG_LEARN_DURATION = 3 s).
        $client->getWebDriver()->wait(15)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === $ready
        );
    }

    /**
     * Wait for the match result to be fully displayed after a SCAN_TICK has been sent.
     *
     * Waits for the status indicator to read "CARD FOUND - HOLD..." which is set
     * synchronously at the end of the showResult XState action — after display-name and
     * display-info are populated.  This is more reliable than waiting for #ui-layer.visible
     * alone because #ui-layer starts at opacity:0 and uses a 0.3 s CSS transition; Chrome's
     * WebDriver getText() returns an empty string for opacity:0 elements, which would cause
     * a false-negative assertNotEmpty on #display-name.
     *
     * Fails the test with diagnostic context if the status is not reached within 8 s.
     */
    private function waitForMatchResult(\Symfony\Component\Panther\Client $client, int $timeout = 8): void
    {
        try {
            $client->waitForElementToContain('#status-indicator', 'CARD FOUND', $timeout);
        } catch (\Facebook\WebDriver\Exception\TimeoutException) {
            $postScan = $client->executeScript(
                'return { actorState: window.tcgActor ? window.tcgActor.getSnapshot().value : "NO_ACTOR",' .
                '         status: document.getElementById("status-indicator").innerText,' .
                '         uiVisible: document.querySelector("#ui-layer.visible") !== null };'
            );
            self::fail(sprintf('Status "CARD FOUND" not found within %ds. Post-scan: %s', $timeout, json_encode($postScan)));
        }
    }

    /**
     * @param string|null $language browser language (Chrome's --lang and the Accept-Language preference), null: the default
     */
    private function createAuthenticatedClient(?string $language = null): \Symfony\Component\Panther\Client
    {
        $chromeOptions = new ChromeOptions();
        $chromeOptions->addArguments([
            '--use-fake-device-for-media-stream',
            '--use-fake-ui-for-media-capture',
            '--ignore-certificate-errors',
        ]);
        if ($language !== null) {
            $chromeOptions->addArguments(['--lang=' . $language]);
        }
        // Pre-grant camera in the Chrome profile. --use-fake-ui-for-media-capture suppresses
        // the permission dialog but in some Chromium builds it does not auto-accept it — the
        // promise hangs indefinitely. Setting the content-setting to 1 (allow) at the profile
        // level bypasses the permission system entirely, making getUserMedia resolve immediately.
        $chromeOptions->setExperimentalOption('prefs', [
            'profile.default_content_setting_values.media_stream_camera' => 1,
        ] + ($language === null ? [] : [
            'intl.accept_languages' => $language,
        ]));

        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability('acceptInsecureCerts', true);
        // The browser console, to see blocked resources (testFullScanFlowRaisesNoContentSecurityPolicyViolation)
        $capabilities->setCapability('goog:loggingPrefs', [
            'browser' => 'ALL',
        ]);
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

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton($language === 'de' ? 'Anmelden' : 'Log in')->form();
        $form['_username'] = self::$testEmail;
        $form['_password'] = self::$testPassword;
        $client->submit($form);

        // Wait until the browser URL no longer contains '/login'.
        // waitFor('body') or waitForElementToNotContain('title',…) both fire too early
        // (body always exists; title may momentarily be absent during transition).
        // A URL-based check is the only reliable signal that the login redirect completed.
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $driver): bool => ! str_contains($driver->getCurrentURL(), '/login')
        );

        return $client;
    }

    private static function seedPostgres(): void
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(new Email(self::$testEmail));
        $user->setPassword($hasher->hashPassword($user, self::$testPassword));
        $user->setIsVerified(true);
        self::$em->persist($user);

        $card = new TcgCardEntity()
            ->setName('E2E Test Cinder Fox')
            ->setCardNumber(new CardNumber('E2E-TEST-001'))
            ->setRarity(new Rarity('RR'))
            ->setImage('https://example.com/cinder-fox.jpg');
        self::$em->persist($card);

        self::$em->flush();
    }

    private static function seedMongo(): void
    {
        $db = self::$dm->getDocumentDatabase(TcgCardDocument::class);
        $db->selectCollection('tcg_cards')->drop();

        // Allow Atlas Local to fully process the drop before starting a new index build.
        // Without this, the index may report READY before the new document is indexed.
        sleep(2);

        // Seed BEFORE creating the search index so the document is part of the initial
        // index build and is guaranteed queryable the moment waitForSearchIndexes returns.
        $card = new TcgCardDocument(
            findId: 'E2E-TEST-001 RR',
            summary: 'E2E Test Cinder Fox card for browser scan test',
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
