<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\CollectionTransferController;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\At;
use App\Tests\Support\Sql;
use App\User\Collection\CollectionCsvParser;
use App\User\Collection\CollectionImportEntry;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(CollectionTransferController::class)]
#[UsesClass(User::class)]
final class CollectionTransferControllerTest extends WebTestCase
{
    private const string OWNER_EMAIL = 'xferw-owner@example.com';

    private const string OTHER_EMAIL = 'xferw-other@example.com';

    private const string HEADER = "find_id,game,set,card_number,name,rarity,quantity,added_at\r\n";

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private User $other;

    private TcgCard $alpha;

    private TcgCard $beta;

    private TcgCard $formula;

    private TcgCard $foreign;

    /**
     * @var list<string>
     */
    private array $files = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $collection = self::getContainer()->get(CollectionEntryRepositoryInterface::class);
        \assert($collection instanceof CollectionEntryRepositoryInterface);
        $this->em = $em;
        $this->collection = $collection;
        $this->deleteFixtures();

        $this->owner = $this->createUser(self::OWNER_EMAIL);
        $this->other = $this->createUser(self::OTHER_EMAIL);
        $game = new TcgGame()->setName('Xferw Game')->setLanguage('en')->setLogo('logo.png');
        $set = new TcgSet()->setName('Xferw Set')->setCode('XW1');
        $game->addSet($set);
        $this->em->persist($game);
        $this->em->persist($set);
        $this->alpha = $this->createCard('Sample Card Alpha', 'XFERW-001', 'C', $set);
        $this->beta = $this->createCard('Sample, "Beta"', 'XFERW-002', 'R', $set);
        $this->formula = $this->createCard('=Sample Formula', '=XFERW-003', 'C', $set);
        $this->foreign = $this->createCard('Sample Card Foreign', 'XFERW-004', 'R', $set);
        $this->em->flush();

        $this->collection->setQuantities($this->owner, [
            new CollectionImportEntry($this->id($this->alpha), 2, null),
            new CollectionImportEntry($this->id($this->beta), 1, null),
            new CollectionImportEntry($this->id($this->formula), 4, null),
        ]);
        $this->collection->add($this->other, $this->foreign);

        $this->client->loginUser($this->owner);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testExportDownloadsTheOwnCollectionAsCsv(): void
    {
        $this->client->request(Request::METHOD_GET, '/collection/export.csv');

        self::assertResponseIsSuccessful();
        self::assertInstanceOf(StreamedResponse::class, $this->client->getResponse());
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertMatchesRegularExpression(
            '/^attachment; filename=collection-' . new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d') . '\.csv$/',
            (string) $this->client->getResponse()->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $records = $this->records($this->client->getInternalResponse()->getContent());
        self::assertSame(['find_id', 'game', 'set', 'card_number', 'name', 'rarity', 'quantity', 'added_at'], At::of($records, 0));
        self::assertCount(4, $records, 'the header and three cards: the card of the other user is not in it');
        self::assertSame(['XFERW-001 C', 'Xferw Game', 'Xferw Set', 'XFERW-001', 'Sample Card Alpha', 'C', '2'], \array_slice(At::of($records, 1), 0, 7));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) At::of(At::of($records, 1), 7));
        self::assertSame('Sample, "Beta"', At::of(At::of($records, 2), 4), 'commas and quotes survive');
        self::assertStringNotContainsString('Foreign', $this->client->getInternalResponse()->getContent());
    }

    public function testExportWritesFormulasWithAnApostrophe(): void
    {
        $this->client->request(Request::METHOD_GET, '/collection/export.csv');

        $records = $this->records($this->client->getInternalResponse()->getContent());
        self::assertSame("'=XFERW-003 C", At::of(At::of($records, 3), 0));
        self::assertSame("'=Sample Formula", At::of(At::of($records, 3), 4));
    }

    public function testExportOfAnEmptyCollectionIsJustTheHeader(): void
    {
        $this->client->loginUser($this->createUser('xferw-empty@example.com'));

        $this->client->request(Request::METHOD_GET, '/collection/export.csv');

        self::assertResponseIsSuccessful();
        self::assertSame(self::HEADER, $this->client->getInternalResponse()->getContent());
    }

    public function testQueryCountOfTheExportGrowsWithTheChunksNotWithTheCards(): void
    {
        $this->client->disableReboot();
        $small = $this->exportQueryCount();
        $this->addBulkCards(1200);
        $large = $this->exportQueryCount();

        // 3 cards: 1 chunk query. 1203 cards: 3 chunks of at most 500, plus nothing per card.
        self::assertSame(2, $large - $small, 'one query per 500 cards, not one per card');
        $records = $this->records($this->client->getInternalResponse()->getContent());
        self::assertCount(1204, $records);
    }

    public function testAnonymousUsersAreSentToTheLoginPage(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_GET, '/collection/export.csv');
        self::assertResponseRedirects('/login');

        $this->client->request(Request::METHOD_POST, '/collection/import', [
            '_csrf_token' => $this->token(),
        ], [
            'file' => $this->upload("find_id,quantity\nXFERW-004 R,5\n"),
        ]);
        self::assertResponseRedirects('/login');
        self::assertNull($this->quantity($this->owner, $this->foreign));
        self::assertSame(1, $this->quantity($this->other, $this->foreign));
    }

    public function testImportSetsQuantitiesAndReportsTheResult(): void
    {
        $this->importCsv("find_id,quantity\nXFERW-001 C,9\nXFERW-002 R,1\nXFERW-004 R,3\n");

        self::assertResponseRedirects('/collection');
        self::assertSame(9, $this->quantity($this->owner, $this->alpha), 'set, not added');
        self::assertSame(1, $this->quantity($this->owner, $this->beta));
        self::assertSame(3, $this->quantity($this->owner, $this->foreign), 'created');
        self::assertSame(4, $this->quantity($this->owner, $this->formula), 'a card that is not in the file stays as it is');
        self::assertSame([
            'success' => ['Import finished: 1 added, 1 changed, 1 unchanged, 0 skipped.'],
        ], $this->flashes());
    }

    public function testImportingTheSameFileAgainChangesNothing(): void
    {
        $csv = "find_id,quantity\nXFERW-001 C,9\nXFERW-004 R,3\n";
        $this->importCsv($csv);
        $this->flashes();
        $before = $this->allEntries();

        $this->importCsv($csv);

        self::assertSame([
            'success' => ['Import finished: 0 added, 0 changed, 2 unchanged, 0 skipped.'],
        ], $this->flashes());
        self::assertSame($before, $this->allEntries(), 'not even the dates change');
    }

    public function testImportSkipsBadRowsAndReportsThemWithoutEchoingTheFile(): void
    {
        $this->importCsv("find_id,quantity\nXFERW-001 C,5\n<b>nope</b>,1\nXFERW-002 R,many\nXFERW-004 R,0\nXFERW-004 R,3\n");

        self::assertSame(5, $this->quantity($this->owner, $this->alpha), 'the valid rows are imported');
        self::assertSame(3, $this->quantity($this->owner, $this->foreign));
        $flashes = $this->flashes();
        self::assertSame('Import finished: 1 added, 1 changed, 0 unchanged, 3 skipped.', At::of(At::of($flashes, 'warning'), 0));
        self::assertSame(
            'Skipped rows (3): row 4: quantity is not a whole number from 1 to 1000000; row 5: quantity is not a whole number from 1 to 1000000; row 3: unknown card',
            At::of(At::of($flashes, 'warning'), 1),
        );
        self::assertStringNotContainsString('nope', json_encode($flashes, \JSON_THROW_ON_ERROR));
    }

    public function testTheSkippedRowListStopsAtTwenty(): void
    {
        $this->importCsv("find_id,quantity\n" . implode('', array_map(static fn (int $i): string => "NOPE-{$i} C,1\n", range(1, 30))));

        $flashes = $this->flashes();
        self::assertStringStartsWith('Skipped rows (first 20 of 30): row 2: unknown card;', At::of(At::of($flashes, 'warning'), 1));
        self::assertSame(20, substr_count(At::of(At::of($flashes, 'warning'), 1), 'unknown card'));
    }

    public function testRoundTripGivesAnotherUserTheSameCollection(): void
    {
        $this->client->request(Request::METHOD_GET, '/collection/export.csv');
        $exported = $this->client->getInternalResponse()->getContent();

        $this->client->loginUser($this->other);
        $this->client->request(Request::METHOD_POST, '/collection/import', [
            '_csrf_token' => $this->token(),
        ], [
            'file' => $this->upload($exported),
        ]);

        self::assertResponseRedirects('/collection');
        self::assertSame(2, $this->quantity($this->other, $this->alpha));
        self::assertSame(1, $this->quantity($this->other, $this->beta));
        self::assertSame(4, $this->quantity($this->other, $this->formula), 'the apostrophe in front of the formula is removed again');
        self::assertSame(1, $this->quantity($this->other, $this->foreign), 'the other user keeps what the file does not mention');
        self::assertSame($this->allEntries($this->owner), $this->allEntries($this->other, $this->foreign), 'including the dates');
        $this->client->loginUser($this->owner);
        self::assertSame(2, $this->quantity($this->owner, $this->alpha), 'the exporting user is untouched');
    }

    public function testImportNeverWritesToAnotherUser(): void
    {
        $this->importCsv("find_id,quantity\nXFERW-004 R,8\n");

        self::assertSame(1, $this->quantity($this->other, $this->foreign));
    }

    public function testImportWithoutAValidTokenIsForbiddenAndChangesNothing(): void
    {
        $before = $this->allEntries();
        $this->client->request(Request::METHOD_POST, '/collection/import', [], [
            'file' => $this->upload("find_id,quantity\nXFERW-001 C,9\n"),
        ]);
        self::assertResponseStatusCodeSame(403, 'no token');

        $this->client->setServerParameter('HTTP_ORIGIN', 'https://evil.example');
        $this->client->request(Request::METHOD_POST, '/collection/import', [
            '_csrf_token' => 'forged',
        ], [
            'file' => $this->upload("find_id,quantity\nXFERW-001 C,9\n"),
        ]);
        self::assertResponseStatusCodeSame(403, 'another origin');

        self::assertSame($before, $this->allEntries());
    }

    public function testImportRequiresPost(): void
    {
        $this->client->request(Request::METHOD_GET, '/collection/import');

        self::assertResponseStatusCodeSame(405);
    }

    public function testAFileOverTheSizeLimitIsRefusedBeforeItIsRead(): void
    {
        $before = $this->allEntries();

        $this->importCsv("find_id,quantity\nXFERW-001 C,9\n" . str_repeat('#', CollectionCsvParser::MAX_BYTES));

        self::assertResponseRedirects('/collection');
        self::assertSame([
            'error' => ['Nothing was imported. The file is larger than 2 MB.'],
        ], $this->flashes());
        self::assertSame($before, $this->allEntries());
    }

    public function testAFileThatPhpRejectedGivesAClearMessage(): void
    {
        $path = $this->tempFile('x');
        $this->post(new UploadedFile($path, 'big.csv', 'text/csv', \UPLOAD_ERR_INI_SIZE, true));

        self::assertResponseRedirects('/collection');
        self::assertStringContainsString('larger than the server accepts', $this->flash('error', 0));
    }

    public function testNoFileGivesAClearMessage(): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/import', [
            '_csrf_token' => $this->token(),
        ]);

        self::assertResponseRedirects('/collection');
        self::assertStringContainsString('No file was uploaded', $this->flash('error', 0));
    }

    public function testFilesThatAreNotCsvGiveAMessageAndNeverAnError(): void
    {
        $before = $this->allEntries();
        $cases = [
            'an image' => ["\x89PNG\r\n\x1A\n\0\0\0\rIHDR\xFF\xFE", 'not UTF-8 text'],
            'a text' => ["Dear user,\nthis is a letter.\n", 'no find_id and no quantity column'],
            'latin-1' => ["find_id,quantity\nCaf\xE9,1\n", 'not UTF-8 text'],
            'html' => ['<html><body>find_id</body></html>', 'no find_id and no quantity column'],
            'empty' => ['', 'The file is empty.'],
        ];
        foreach ($cases as $name => [$content, $message]) {
            $this->importCsv($content);

            self::assertResponseRedirects('/collection', null, $name);
            $flash = $this->flash('error', 0);
            self::assertStringStartsWith('Nothing was imported.', $flash, $name);
            self::assertStringContainsString($message, $flash, $name);
        }
        self::assertSame($before, $this->allEntries());
    }

    public function testImportsAreRateLimited(): void
    {
        $this->client->disableReboot();
        for ($i = 0; $i < 10; ++$i) {
            $this->importCsv("find_id,quantity\nXFERW-001 C,2\n");
            self::assertSame('Import finished: 0 added, 0 changed, 1 unchanged, 0 skipped.', $this->flash('success', 0));
        }

        $this->importCsv("find_id,quantity\nXFERW-001 C,7\n");

        self::assertResponseRedirects('/collection');
        self::assertSame([
            'error' => ['Too many imports. Please wait a minute and try again.'],
        ], $this->flashes());
        self::assertSame(2, $this->quantity($this->owner, $this->alpha), 'the limited import did nothing');
    }

    public function testTheCollectionPageOffersExportAndImport(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/collection');

        self::assertResponseIsSuccessful();
        self::assertSame('/collection/export.csv', $crawler->filter('[data-testid=collection-transfer] a[download]')->attr('href'));
        $form = $crawler->filter('form[action="/collection/import"]');
        self::assertCount(1, $form);
        self::assertSame('post', $form->attr('method'));
        self::assertSame('multipart/form-data', $form->attr('enctype'));
        self::assertCount(1, $form->filter('input[type=file][name=file]'));
        self::assertGreaterThan(0, \strlen((string) $form->filter('input[name=_csrf_token]')->attr('value')));
        self::assertSame('CSV file (up to 2 MB)', trim($form->filter('label')->text()));
    }

    public function testTheImportFormWorksFromTheRealPage(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/collection');
        $form = $crawler->filter('form[action="/collection/import"]')->form();
        $field = $form['file'];
        \assert($field instanceof FileFormField);
        $field->upload($this->tempFile("find_id,quantity\nXFERW-001 C,6\n"));

        $this->client->submit($form);

        self::assertResponseRedirects('/collection');
        self::assertSame(6, $this->quantity($this->owner, $this->alpha));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert', 'Import finished');
    }

    private function importCsv(string $content): void
    {
        $this->post($this->upload($content));
    }

    private function post(UploadedFile $file): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/import', [
            '_csrf_token' => $this->token(),
        ], [
            'file' => $file,
        ]);
    }

    private function upload(string $content): UploadedFile
    {
        return new UploadedFile($this->tempFile($content), 'collection.csv', 'text/csv', null, true);
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xfer');
        \assert(\is_string($path));
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    /**
     * Flash messages of the session by type; reading them removes them.
     *
     * @return array<string, list<string>>
     */
    private function flashes(): array
    {
        $session = $this->client->getRequest()->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        /** @var array<string, list<string>> $flashes */
        $flashes = $session->getFlashBag()->all();
        $session->save(); // persists the removal, so that the next request does not show them again

        return $flashes;
    }

    private function flash(string $type, int $index): string
    {
        return At::of(At::of($this->flashes(), $type), $index);
    }

    /**
     * @return list<list<string|null>>
     */
    private function records(string $csv): array
    {
        $handle = fopen('php://memory', 'r+');
        \assert(\is_resource($handle));
        fwrite($handle, $csv);
        rewind($handle);
        $records = [];
        while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $records[] = $record;
        }
        fclose($handle);

        return $records;
    }

    private function exportQueryCount(): int
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        \assert($holder instanceof DebugDataHolder);
        $holder->reset();
        $this->client->request(Request::METHOD_GET, '/collection/export.csv');
        self::assertResponseIsSuccessful();

        return \count(array_filter(
            $holder->getData()['default'] ?? [],
            static fn (array $query): bool => \is_string($query['sql'] ?? null) && str_contains($query['sql'], 'LATERAL'),
        ));
    }

    private function addBulkCards(int $count): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'INSERT INTO tcg_card (find_id, name, card_number, rarity, potential_errors, llm_data, image, source_data)'
            . ' SELECT \'XFERW-B\' || i || \' C\', \'Bulk Card \' || i, \'XFERW-B\' || i, \'C\', \'[]\', \'{}\', \'x\', \'{}\''
            . ' FROM generate_series(1, :count) AS i',
            [
                'count' => $count,
            ],
        );
        $connection->executeStatement(
            'INSERT INTO user_tcg_card (user_id, tcg_card_id, quantity, added_at)'
            . ' SELECT :user, id, 1, NOW() FROM tcg_card WHERE card_number LIKE \'XFERW-B%\'',
            [
                'user' => $this->owner->getId(),
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allEntries(?User $user = null, ?TcgCard $excluding = null): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT tcg_card_id, quantity, added_at FROM user_tcg_card WHERE user_id = :user AND tcg_card_id <> :excluded ORDER BY tcg_card_id',
            [
                'user' => ($user ?? $this->owner)->getId(),
                'excluded' => $excluding?->getId() ?? 0,
            ],
        );
    }

    private function id(TcgCard $card): int
    {
        return $card->getId() ?? throw new \LogicException('The fixture card is not persisted.');
    }

    private function token(): string
    {
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        \assert($tokenManager instanceof CsrfTokenManagerInterface);

        return $tokenManager->getToken(CollectionTransferController::CSRF_TOKEN_ID)->getValue();
    }

    private function quantity(User $user, TcgCard $card): ?int
    {
        $quantity = $this->em->getConnection()->fetchOne(
            'SELECT quantity FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card',
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        );

        return $quantity === false ? null : Sql::int($quantity);
    }

    private function createUser(string $email): User
    {
        $user = new User();
        $user->setEmail(new Email($email));
        $user->setPassword('x');
        $user->setIsVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createCard(string $name, string $number, string $rarity, TcgSet $set): TcgCard
    {
        $card = new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity($rarity))
            ->setImage('https://example.com/card.jpg');
        $this->em->persist($card);
        $set->addCard($card);

        return $card;
    }

    private function deleteFixtures(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'xferw-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'XFERW-%\' OR card_number LIKE \'=XFERW-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE code = \'XW1\'');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = \'Xferw Game\'');
        $this->em->clear();
    }
}
