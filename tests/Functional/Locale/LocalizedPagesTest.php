<?php

declare(strict_types=1);

namespace App\Tests\Functional\Locale;

use App\Controller\BrowseController;
use App\Controller\CardController;
use App\Controller\CollectionController;
use App\Controller\CollectionTransferController;
use App\Controller\MatchController;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Collection\SkippedRow;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The pages of a signed-in user in German and in English: texts, plurals, flash messages and the texts that the scan page
 * hands to its JavaScript.
 */
#[CoversClass(CollectionController::class)]
#[CoversClass(CollectionTransferController::class)]
#[CoversClass(BrowseController::class)]
#[CoversClass(CardController::class)]
#[CoversClass(MatchController::class)]
#[CoversClass(SkippedRow::class)]
#[UsesClass(User::class)]
final class LocalizedPagesTest extends WebTestCase
{
    private const string GERMAN = 'de-DE,de;q=0.9,en;q=0.8';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private User $owner;

    private TcgCard $alpha;

    private TcgCard $beta;

    private int $setId;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $collection = self::getContainer()->get(CollectionEntryRepositoryInterface::class);
        \assert($collection instanceof CollectionEntryRepositoryInterface);
        $this->em = $em;
        $this->deleteFixtures();

        $this->owner = new User();
        $this->owner->setEmail(new Email('i18n-web-owner@example.com'));
        $this->owner->setPassword('x');
        $this->owner->setIsVerified(true);
        $this->em->persist($this->owner);
        $game = new TcgGame()->setName('I18n Web Game')->setLanguage('en')->setLogo('/demo/images/logo.png');
        $set = new TcgSet()->setName('I18n Web Set')->setCode('I18N1');
        $game->addSet($set);
        $this->em->persist($game);
        $this->em->persist($set);
        $this->alpha = $this->createCard('Sample Card Alpha', 'I18N-W-001', 'C', $set);
        $this->beta = $this->createCard('Sample Card Beta', 'I18N-W-002', 'R', $set);
        $this->em->flush();
        $this->setId = (int) $set->getId();

        $collection->add($this->owner, $this->alpha);
        $collection->add($this->owner, $this->alpha);
        $collection->add($this->owner, $this->beta);

        $this->client->loginUser($this->owner);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testTheCollectionPageIsGerman(): void
    {
        $crawler = $this->get('/collection', self::GERMAN);

        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSame('2 verschiedene Karten, insgesamt 3 Exemplare', $this->text($crawler->filter('[data-testid=collection-totals]')));
        self::assertStringContainsString('Seltenheit', $crawler->filter('form[role=search]')->text());
        self::assertStringContainsString('Alle Spiele', $crawler->filter('form[role=search]')->text());
        self::assertStringContainsString('×2', $this->text($crawler->filter('[data-card-id="' . $this->id($this->alpha) . '"] [data-testid=quantity]')));
        self::assertStringContainsString('Exemplare', $this->text($crawler->filter('[data-card-id="' . $this->id($this->alpha) . '"] [data-testid=quantity]')));
        self::assertSame('Ein Exemplar von Sample Card Alpha entfernen', $crawler->filter('form[action$="/decrease"] button')->first()->attr('aria-label'));
        self::assertStringContainsString('Meine Sammlung', $crawler->filter('nav')->text());
        self::assertStringContainsString('Abmelden', $crawler->filter('nav')->text());
        self::assertStringContainsString('CSV exportieren', $crawler->filter('[data-testid=collection-transfer]')->text());
        // The confirmation of the destructive button is in German, too
        self::assertSame(
            'Sample Card Alpha mit allen Exemplaren aus deiner Sammlung entfernen?',
            $crawler->filter('form[action$="/remove"]')->first()->attr('data-confirm-message-value'),
        );
    }

    public function testTheCollectionPageIsEnglishForEnglishAndOtherBrowsers(): void
    {
        foreach (['en-US,en;q=0.9', 'fr-FR,fr;q=0.9'] as $header) {
            $crawler = $this->get('/collection', $header);

            self::assertSame('en', $crawler->filter('html')->attr('lang'), $header);
            self::assertSame('2 distinct cards, 3 copies in total', $this->text($crawler->filter('[data-testid=collection-totals]')), $header);
        }
    }

    public function testASingleCopyUsesTheSingularInBothLanguages(): void
    {
        $german = $this->get('/card/' . $this->id($this->beta), self::GERMAN);
        self::assertSame('Du besitzt 1 Exemplar.', $this->text($german->filter('[data-testid=card-quantity]')));
        self::assertStringContainsString('Spiel und Set', $german->filter('dl')->text());

        $english = $this->get('/card/' . $this->id($this->beta), 'en');
        self::assertSame('You own 1 copy.', $this->text($english->filter('[data-testid=card-quantity]')));
        self::assertStringContainsString('Game and set', $english->filter('dl')->text());
    }

    public function testTheCardPageIsGerman(): void
    {
        $crawler = $this->get('/card/' . $this->id($this->alpha), self::GERMAN);

        self::assertResponseIsSuccessful();
        self::assertSame('Du besitzt 2 Exemplare.', $this->text($crawler->filter('[data-testid=card-quantity]')));
        self::assertStringContainsString('Nummer', $crawler->filter('dl')->text());
        self::assertStringContainsString('In meiner Sammlung', $crawler->filter('main')->text());
    }

    public function testTheCardBrowserIsGerman(): void
    {
        $crawler = $this->get('/browse', self::GERMAN);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Spielebibliothek');
        self::assertStringContainsString('1 Set', $crawler->filter('button[data-browse-label-param="I18n Web Game"]')->text());
        self::assertSame('Alle Spiele', $crawler->filter('[data-controller=browse]')->attr('data-browse-all-games-label-value'));

        $sets = $this->get('/browse/game/' . $this->gameId() . '/sets', self::GERMAN);
        self::assertStringContainsString('1 Set verfügbar', $sets->filter('p')->first()->text());
        self::assertStringContainsString('2 Karten', $sets->filter('button[data-browse-label-param="I18n Web Set"]')->text());

        $cards = $this->get('/browse/set/' . $this->setId . '/cards', self::GERMAN);
        self::assertStringContainsString('2 Karten', $cards->filter('p')->first()->text());
        self::assertSame('Kartendetails', trim($cards->filter('dialog .modal-action a')->first()->text()));
    }

    /**
     * Issue #28: the card tiles are real controls. A button can be reached with Tab and operated with Enter and Space;
     * its accessible name is the card name (the alt text of its picture); the name overlay is decoration for sighted users.
     */
    public function testTheCardTilesOfTheBrowserAreButtonsNamedAfterTheCard(): void
    {
        $crawler = $this->get('/browse/set/' . $this->setId . '/cards', 'en');

        $tiles = $crawler->filter('button[data-testid=card-tile]');
        self::assertCount(2, $tiles);
        $tile = $tiles->first();
        self::assertSame('button', $tile->attr('type'));
        self::assertSame('dialog', $tile->attr('aria-haspopup'));
        self::assertSame('click->browse#openCard', $tile->attr('data-action'));
        self::assertNull($tile->attr('tabindex'), 'a button needs no tabindex to be focusable');
        self::assertSame('Sample Card Alpha', $tile->filter('img')->attr('alt'), 'the picture gives the button its accessible name');
        self::assertSame('', trim($tile->text()), 'no visible text inside the button that would change its name');
        self::assertStringContainsString('focus-visible:outline', (string) $tile->attr('class'), 'a visible focus style');

        $dialogId = (string) $tile->attr('data-browse-modal-id-param');
        $dialog = $crawler->filter('dialog#' . $dialogId);
        self::assertCount(1, $dialog);
        self::assertSame($dialogId . '-title', $dialog->attr('aria-labelledby'));
        self::assertSame('Sample Card Alpha', trim($dialog->filter('#' . $dialogId . '-title')->text()));

        $overlay = $tile->ancestors()->first()->filter('[aria-hidden=true]');
        self::assertStringContainsString('Sample Card Alpha', $overlay->text(), 'the name overlay stays for sighted users');
        self::assertStringContainsString('group-focus-within:opacity-100', (string) $overlay->attr('class'), 'and is shown on keyboard focus');
        self::assertStringContainsString('pointer-events-none', (string) $overlay->attr('class'), 'and does not cover the tile');
    }

    public function testTheScanPageHandsItsTextsToTheControllerInTheLanguageOfThePage(): void
    {
        $german = $this->get('/match', self::GERMAN);
        $english = $this->get('/match', 'en');

        self::assertResponseIsSuccessful();
        $germanMessages = $this->messages($german);
        $englishMessages = $this->messages($english);
        self::assertSame('KEIN TREFFER', $germanMessages['no_match'] ?? null);
        self::assertSame('NO MATCH', $englishMessages['no_match'] ?? null);
        self::assertSame('ID: {findId} | Bestätigt', $germanMessages['result_info'] ?? null, 'the parameter stays a placeholder for the script');
        self::assertSame('ID: {findId} | Confirmed', $englishMessages['result_info'] ?? null);
        self::assertSame(array_keys($englishMessages), array_keys($germanMessages));
        self::assertSame('STARTET ...', $this->text($german->filter('#status-indicator')));
        self::assertSame('INITIALIZING...', $this->text($english->filter('#status-indicator')));
        self::assertSame('Rückgängig', $this->text($german->filter('#undo-btn')));
        self::assertSame('Falsche Karte', $this->text($german->filter('#wrong-card-btn')));
        self::assertSame('de', $german->filter('html')->attr('lang'));
    }

    public function testEveryTextOfTheScanScriptHasAMessage(): void
    {
        // The keys used by assets/scan/*.js: setStatus('...'), t('...'), the labels of api.js
        $source = '';
        $scripts = glob(\dirname(__DIR__, 3) . '/assets/scan/*.js');
        self::assertIsArray($scripts);
        foreach ($scripts as $file) {
            $source .= (string) file_get_contents($file);
        }
        preg_match_all("/(?:this\\.t|setStatus|showError)\\('([a-z_]+)'/", $source, $calls);
        preg_match_all("/LABEL_[A-Z_]+ = '([a-z_]+)'/", $source, $labels);
        preg_match_all("/'(copy_taken_back_pick|select_card|is_this_your_card|camera_error|no_camera_demo)'/", $source, $others);
        $used = array_unique([...$calls[1], ...$labels[1], ...$others[1]]);
        $provided = array_keys($this->messages($this->get('/match', 'en')));

        self::assertNotSame([], $used);
        self::assertSame([], array_values(array_diff($used, $provided)), 'a message the script asks for is missing in the template');
        self::assertSame([], array_values(array_diff($provided, $used)), 'a message of the template that no script uses');
    }

    public function testAFlashMessageIsAnnouncedAndGerman(): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/increase', [
            '_csrf_token' => $this->token(CollectionController::CSRF_TOKEN_ID),
        ], [], [
            'HTTP_ACCEPT_LANGUAGE' => self::GERMAN,
        ]);
        self::assertResponseRedirects('/collection');

        $crawler = $this->client->followRedirect();

        $alert = $crawler->filter('.toast .alert-success');
        self::assertSame('Ein Exemplar von Sample Card Alpha hinzugefügt. Du besitzt jetzt 3.', trim($alert->filter('span')->first()->text()));
        self::assertSame('status', $alert->attr('role'), 'a screen reader announces the message');
        self::assertSame('Schließen', $alert->filter('button')->attr('aria-label'));
    }

    public function testAnErrorFlashIsAnAlert(): void
    {
        $this->post('/collection/import', [], 'en');
        $crawler = $this->client->followRedirect();

        self::assertSame('alert', $crawler->filter('.toast .alert-error')->attr('role'));
    }

    public function testThePageHasASkipLinkToTheMainContent(): void
    {
        $crawler = $this->get('/collection', self::GERMAN);

        $link = $crawler->filter('a[href="#main"]');
        self::assertCount(1, $link);
        self::assertSame('Zum Hauptinhalt springen', trim($link->text()));
        self::assertCount(1, $crawler->filter('main#main'));
        self::assertSame('a', $crawler->filter('body > *')->first()->nodeName(), 'the first thing in the page to tab to');
    }

    public function testTheImportReportsInGerman(): void
    {
        $file = $this->csv("find_id,quantity\nI18N-W-001 C,5\nNOPE-1 X,2\nI18N-W-002 R,0\n");

        $this->post('/collection/import', [], self::GERMAN, $file);

        self::assertResponseRedirects('/collection');
        $crawler = $this->client->followRedirect();
        $flashes = $crawler->filter('.toast .alert > span')->each(static fn (Crawler $flash): string => trim($flash->text()));
        self::assertSame([
            'Import abgeschlossen: 0 hinzugefügt, 1 geändert, 0 unverändert, 2 übersprungen.',
            'Übersprungene Zeilen (2): Zeile 4: quantity ist keine ganze Zahl von 1 bis 1000000; Zeile 3: unbekannte Karte',
        ], $flashes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFileProvider(): iterable
    {
        yield 'empty' => ['', 'Es wurde nichts importiert. Die Datei ist leer.'];
        yield 'not UTF-8' => ["find_id,quantity\nCaf\xE9,1\n", 'Es wurde nichts importiert. Die Datei ist kein UTF-8-Text. Speichere sie als „CSV UTF-8“ und versuche es noch einmal.'];
        yield 'no header' => ["hello world\n", 'Es wurde nichts importiert. Die Datei ist kein Sammlungsexport: In der Kopfzeile fehlen die Spalten find_id und quantity. Verwende eine Datei, die mit „CSV exportieren“ erstellt wurde.'];
        yield 'one column missing' => ["name,quantity\nx,1\n", 'Es wurde nichts importiert. Die Datei ist kein Sammlungsexport: In der Kopfzeile fehlt die Spalte find_id. Verwende eine Datei, die mit „CSV exportieren“ erstellt wurde.'];
    }

    #[DataProvider('badFileProvider')]
    public function testAFileThatCannotBeImportedIsExplainedInGerman(string $content, string $message): void
    {
        $this->post('/collection/import', [], self::GERMAN, $this->csv($content));

        $crawler = $this->client->followRedirect();

        self::assertSame($message, trim($crawler->filter('.toast .alert-error span')->first()->text()));
    }

    public function testEverySkipReasonHasATranslationInBothLanguages(): void
    {
        $translator = self::getContainer()->get('translator');
        \assert($translator instanceof \Symfony\Contracts\Translation\TranslatorInterface);
        $reasons = [
            new SkippedRow(2, 'the card is already in row 7'),
            new SkippedRow(2, 'column find_id is missing or empty'),
            new SkippedRow(2, 'quantity is not a whole number from 1 to 1000000'),
            new SkippedRow(2, 'unknown card'),
        ];

        foreach ($reasons as $reason) {
            self::assertStringStartsWith('csv.skip.', $reason->translationKey(), $reason->reason);
            // English: the translation says what the fixed reason text says
            self::assertSame($reason->reason, $translator->trans($reason->translationKey(), $reason->translationParameters(), null, 'en'));
            self::assertNotSame($reason->reason, $translator->trans($reason->translationKey(), $reason->translationParameters(), null, 'de'));
        }
        self::assertSame('some other reason', new SkippedRow(2, 'some other reason')->translationKey(), 'an unknown reason is shown as it is');
    }

    private function get(string $url, string $acceptLanguage): Crawler
    {
        return $this->client->request(Request::METHOD_GET, $url, [], [], [
            'HTTP_ACCEPT_LANGUAGE' => $acceptLanguage,
        ]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function post(string $url, array $parameters, string $acceptLanguage, ?UploadedFile $file = null): void
    {
        $this->client->request(Request::METHOD_POST, $url, $parameters + [
            '_csrf_token' => $this->token(CollectionTransferController::CSRF_TOKEN_ID),
        ], $file instanceof UploadedFile ? [
            'file' => $file,
        ] : [], [
            'HTTP_ACCEPT_LANGUAGE' => $acceptLanguage,
        ]);
    }

    private function csv(string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'i18n-csv');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'collection.csv', 'text/csv', null, true);
    }

    /**
     * @return array<string, string>
     */
    private function messages(Crawler $crawler): array
    {
        $json = $crawler->filter('body')->attr('data-scan-messages-value');
        self::assertIsString($json);
        $messages = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($messages);

        $typed = [];
        foreach ($messages as $key => $text) {
            $typed[(string) $key] = \is_string($text) ? $text : '';
        }

        return $typed;
    }

    private function text(Crawler $crawler): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($crawler->text()));
    }

    private function token(string $id): string
    {
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        \assert($tokenManager instanceof CsrfTokenManagerInterface);

        return $tokenManager->getToken($id)->getValue();
    }

    private function id(TcgCard $card): int
    {
        return $card->getId() ?? throw new \LogicException('The fixture card is not persisted.');
    }

    private function gameId(): int
    {
        return Sql::int($this->em->getConnection()->fetchOne('SELECT id FROM tcg_game WHERE name = \'I18n Web Game\''));
    }

    private function createCard(string $name, string $number, string $rarity, TcgSet $set): TcgCard
    {
        $card = new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity($rarity))
            ->setImage('/demo/images/sample.png');
        $this->em->persist($card);
        $set->addCard($card);

        return $card;
    }

    private function deleteFixtures(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'i18n-web-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'I18N-W-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE code = \'I18N1\'');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = \'I18n Web Game\'');
        $this->em->clear();
    }
}
