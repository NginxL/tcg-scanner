<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Browser E2E test of the undo and the correction of a confirmed scan. The match request is answered by the page's
 * own fetch stub (no vector search, no paid call); the confirm and undo requests are real and change the database.
 */
final class UndoTest extends PantherTestCase
{
    private const string EMAIL = 'e2e-undo@example.com';

    private const string PASSWORD = 'e2eundopassword';

    private static EntityManagerInterface $em;

    private static User $user;

    private static TcgCard $cardA;

    private static TcgCard $cardB;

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
        self::$user = $user;
        self::$cardA = self::createCard('E2E Undo Card A', 'E2E-UNDO-001');
        self::$cardB = self::createCard('E2E Undo Card B', 'E2E-UNDO-002');
        self::$em->flush();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        $connection = self::$em->getConnection();
        $connection->executeStatement('DELETE FROM "user" WHERE email = :email', [
            'email' => self::EMAIL,
        ]);
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'E2E-UNDO-%\'');

        parent::tearDownAfterClass();
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::$em->getConnection()->executeStatement('DELETE FROM user_tcg_card WHERE user_id = :user', [
            'user' => self::$user->getId(),
        ]);
    }

    public function testUndoTakesTheCopyBackWhileTheScannerWaitsForTheCardToLeave(): void
    {
        $collection = self::getContainer()->get(CollectionEntryRepositoryInterface::class);
        \assert($collection instanceof CollectionEntryRepositoryInterface);
        $collection->add(self::$user, self::$cardA);

        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->stubMatch($client, [self::$cardA]);

        // A card appears and is scanned and confirmed by the page itself
        $this->showPicture($client, 'white');
        $client->waitForElementToContain('#status-indicator', 'CARD FOUND', 15);
        self::assertSame(2, $this->quantityOf(self::$cardA), 'the scan added a copy');
        $client->waitForElementToContain('#status-indicator', 'REMOVE CARD', 15);

        // The mistake is noticed now, while the card still lies in the frame
        self::assertTrue($this->isShown($client, 'undo-btn'), 'Undo stays available while the page waits for the card to leave');
        self::assertFalse($this->isShown($client, 'wrong-card-btn'), 'a single candidate has no alternatives to offer');
        $client->findElement(WebDriverBy::id('undo-btn'))->click();

        $client->waitForElementToContain('#status-indicator', 'COPY TAKEN BACK', 8);
        self::assertSame(1, $this->quantityOf(self::$cardA), 'the quantity is back to its old value');
        self::assertFalse($this->isShown($client, 'undo-btn'), 'the copy is taken back once');
        self::assertSame(1, $client->executeScript('return window.matchRequests'), 'no second match request');
    }

    public function testWrongCardOffersTheOtherCandidatesAndTheSecondTapConfirmsTheRightOne(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->stubMatch($client, [self::$cardA, self::$cardB]);

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        $client->waitFor('#choices-list.visible', 8);
        // The wrong one is picked first
        $client->findElement(WebDriverBy::cssSelector('#choices-list .choice-btn[data-find-id="E2E-UNDO-001 RR"]'))->click();
        $client->waitForElementToContain('#status-indicator', 'CARD FOUND', 8);
        self::assertSame(1, $this->quantityOf(self::$cardA));

        // Tap 1: wrong card
        self::assertTrue($this->isShown($client, 'wrong-card-btn'));
        $client->findElement(WebDriverBy::id('wrong-card-btn'))->click();
        $client->waitForElementToContain('#status-indicator', 'PICK THE RIGHT CARD', 8);
        self::assertSame(0, $this->quantityOf(self::$cardA), 'the wrong copy is taken back');
        $client->waitFor('#choices-list.visible', 5);
        $choices = $client->getCrawler()->filter('#choices-list .choice-btn');
        self::assertCount(1, $choices, 'only the other candidate is offered');
        self::assertSame('E2E-UNDO-002 RR', $choices->attr('data-find-id'));

        // Tap 2: the right card
        $client->findElement(WebDriverBy::cssSelector('#choices-list .choice-btn'))->click();
        $client->waitForElementToContain('#status-indicator', 'CARD FOUND', 8);
        self::assertSame(0, $this->quantityOf(self::$cardA));
        self::assertSame(1, $this->quantityOf(self::$cardB), 'the collection holds the second card only');
        self::assertSame(1, $client->executeScript('return window.matchRequests'), 'a correction makes no second match request');
    }

    public function testAClearMatchWithARunnerUpIsSavedOnItsOwnAndWrongCardOffersTheRunnerUp(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/match?_test=1');
        $this->waitForReadyState($client);
        $this->stubMatch($client, [self::$cardA, self::$cardB], autoSave: true);

        $client->executeScript("window.tcgActor.send({ type: 'SCAN_TICK' })");
        // No choice list: the server says the first candidate is clear
        $client->waitForElementToContain('#status-indicator', 'CARD FOUND', 8);
        self::assertSame(1, $this->quantityOf(self::$cardA), 'the best candidate was saved on its own');
        self::assertSame(0, $this->quantityOf(self::$cardB));

        // It was the wrong one: the runner-up of the same match is offered, with no second match request
        self::assertTrue($this->isShown($client, 'wrong-card-btn'));
        $client->findElement(WebDriverBy::id('wrong-card-btn'))->click();
        $client->waitForElementToContain('#status-indicator', 'PICK THE RIGHT CARD', 8);
        self::assertSame(0, $this->quantityOf(self::$cardA));
        $choices = $client->getCrawler()->filter('#choices-list .choice-btn');
        self::assertCount(1, $choices);
        self::assertSame('E2E-UNDO-002 RR', $choices->attr('data-find-id'));

        $client->findElement(WebDriverBy::cssSelector('#choices-list .choice-btn'))->click();
        $client->waitForElementToContain('#status-indicator', 'CARD FOUND', 8);
        self::assertSame(1, $this->quantityOf(self::$cardB));
        self::assertSame(1, $client->executeScript('return window.matchRequests'));
    }

    private function quantityOf(TcgCard $card): int
    {
        return Sql::int(self::$em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card',
            [
                'user' => self::$user->getId(),
                'card' => $card->getId(),
            ],
        ));
    }

    private function isShown(Client $client, string $id): bool
    {
        return $client->executeScript(
            'const e = document.getElementById(' . json_encode($id, JSON_THROW_ON_ERROR) . ');'
            . 'return e !== null && e.getClientRects().length > 0;'
        ) === true;
    }

    /**
     * Answers POST /api/match with the given cards as candidates (and counts the calls in window.matchRequests);
     * everything else, the confirm and the undo request included, goes to the server.
     *
     * @param list<TcgCard> $cards
     */
    private function stubMatch(Client $client, array $cards, ?bool $autoSave = null): void
    {
        $candidates = [];
        foreach ($cards as $index => $card) {
            $candidates[] = [
                'score' => 0.95 - $index * 0.04,
                'tcgCard' => [
                    'name' => $card->getName(),
                    'findId' => $card->getFindId()?->value(),
                ],
            ];
        }
        // Without $autoSave the answer has no such field, like before the server decided
        $answer = $autoSave === null ? [
            'candidates' => $candidates,
        ] : [
            'candidates' => $candidates,
            'autoSave' => $autoSave,
        ];
        $client->executeScript(
            'window.matchRequests = 0; const realFetch = window.fetch.bind(window);'
            . 'window.fetch = (url, opts) => {'
            . '    if (typeof url === "string" && url.endsWith("/api/match")) {'
            . '        window.matchRequests++;'
            . '        return Promise.resolve(new Response(JSON.stringify(' . json_encode($answer, JSON_THROW_ON_ERROR) . '),'
            . '            { status: 200, headers: { "Content-Type": "application/json" } }));'
            . '    }'
            . '    return realFetch(url, opts);'
            . '};'
        );
    }

    /**
     * Replaces the camera picture by a plain canvas: black is the learned background, white is "a card in the frame".
     */
    private function showPicture(Client $client, string $colour): void
    {
        $client->executeScript(
            'const c = document.createElement("canvas"); c.width = 640; c.height = 480;'
            . 'const x = c.getContext("2d"); x.fillStyle = ' . json_encode($colour, JSON_THROW_ON_ERROR) . '; x.fillRect(0, 0, 640, 480);'
            . 'document.getElementById("video").srcObject = c.captureStream(10);'
        );
    }

    /**
     * Waits for the camera, swaps the animated fake stream for a static black canvas (it is the learned background and
     * keeps the motion detector quiet) and waits until the scanner is idle.
     */
    private function waitForReadyState(Client $client): void
    {
        $client->getWebDriver()->wait(20)->until(
            static fn (RemoteWebDriver $d): bool => \in_array(
                $d->findElement(WebDriverBy::id('status-indicator'))->getText(), // @phpstan-ignore shipmonk.checkedExceptionInCallable
                ['CALIBRATING...', 'PLACE CARD IN FRAME...'],
                true
            )
        );
        $this->showPicture($client, 'black');
        $client->getWebDriver()->wait(15)->until(
            // @phpstan-ignore shipmonk.checkedExceptionInCallable
            static fn (RemoteWebDriver $d): bool => $d->findElement(WebDriverBy::id('status-indicator'))
                ->getText() === 'PLACE CARD IN FRAME...'
        );
    }

    private function createAuthenticatedClient(): Client
    {
        $chromeOptions = new ChromeOptions();
        $chromeOptions->addArguments([
            '--use-fake-device-for-media-stream',
            '--use-fake-ui-for-media-capture',
            '--ignore-certificate-errors',
        ]);
        $chromeOptions->setExperimentalOption('prefs', [
            'profile.default_content_setting_values.media_stream_camera' => 1,
        ]);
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

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Log in')->form();
        $form['_username'] = self::EMAIL;
        $form['_password'] = self::PASSWORD;
        $client->submit($form);
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $driver): bool => ! str_contains($driver->getCurrentURL(), '/login')
        );

        return $client;
    }

    private static function createCard(string $name, string $number): TcgCard
    {
        $card = new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity('RR'))
            ->setImage('https://example.com/card.jpg');
        self::$em->persist($card);

        return $card;
    }
}
