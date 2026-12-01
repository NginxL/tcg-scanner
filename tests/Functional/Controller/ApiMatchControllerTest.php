<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiMatchController;
use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Stub\FixedVectorizer;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[CoversClass(ApiMatchController::class)]
#[UsesClass(FixedVectorizer::class)]
final class ApiMatchControllerTest extends WebTestCase
{
    private const string TEST_EMAIL = 'functional-test@example.com';

    private const string FIND_ID = 'TEST-001 RR';

    /**
     * Seed Postgres (User + TcgCard) and MongoDB once for the class, then build the
     * vector search index. Document seeding BEFORE createSearchIndexes() ensures the
     * record is included in the initial index build and is queryable immediately.
     *
     * NOTE: dropping a collection also destroys its vector index. Individual tests must
     * never drop tcg_cards — use deleteMany() to clear documents while preserving the index.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $dm = self::getContainer()->get(DocumentManager::class);
        assert($dm instanceof DocumentManager);

        self::cleanPostgres($em);
        self::cleanMongo($dm);
        sleep(2);

        // Seed Postgres: one test user + one TcgCard entity (controller looks this up after the MongoDB match)
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        assert($hasher instanceof UserPasswordHasherInterface);
        $user = new User();
        $user->setEmail(new Email(self::TEST_EMAIL));
        $user->setPassword($hasher->hashPassword($user, 'test-pass'));
        $user->setIsVerified(true);
        $em->persist($user);

        $card = new TcgCardEntity()
            ->setName('Test Pikachu')
            ->setCardNumber(new CardNumber('TEST-001'))
            ->setRarity(new Rarity('RR'))
            ->setImage('https://example.com/card.jpg');
        $em->persist($card);
        $em->flush();

        // Seed MongoDB: document with the fixed vector so dot-product score ≈ 1.0
        $mongoCard = new TcgCardDocument(
            findId: self::FIND_ID,
            summary: 'Test Pikachu card',
            imageUrls: [],
            embeddingVector: FixedVectorizer::vectorData(),
        );
        $dm->persist($mongoCard);
        $dm->flush();
        $dm->clear();

        $schemaManager = $dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();
        $schemaManager->waitForSearchIndexes([TcgCardDocument::class], 30_000);

        self::ensureKernelShutdown();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $dm = self::getContainer()->get(DocumentManager::class);
        assert($dm instanceof DocumentManager);
        self::cleanPostgres($em);
        self::cleanMongo($dm);
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    public function testUnauthenticatedIsRejected(): void
    {
        $client = self::createClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match');

        self::assertResponseRedirects('/login');
    }

    public function testMissingImageReturnsBadRequest(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match');

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * Verifies the full JSON contract the frontend XState machine depends on:
     *   data.candidates[0].score     — used for the MIN_SCORE threshold check
     *   data.candidates[0].tcgCard.name — displayed in the result overlay
     *   data.candidates[0].tcgCard.findId — used to identify the card
     */
    public function testMatchReturnsCorrectJsonShape(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var Response $response */
        $response = $client->getResponse();
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true);

        self::assertArrayHasKey('candidates', $data, '"candidates" array is required by the JS doScan actor');
        self::assertIsArray($data['candidates']);
        self::assertNotEmpty($data['candidates'], 'A high-score match must appear in candidates');

        assert(isset($data['candidates'][0]));
        /** @var array<string, mixed> $first */
        $first = $data['candidates'][0];
        self::assertArrayHasKey('score', $first);
        self::assertIsNumeric($first['score']);
        self::assertGreaterThanOrEqual(0.85, $first['score']);
        self::assertArrayHasKey('tcgCard', $first);
        /** @var array<string, mixed> $tcgCard */
        $tcgCard = $first['tcgCard'];
        assert(isset($tcgCard['name'], $tcgCard['findId']));
        self::assertSame('Test Pikachu', $tcgCard['name']);
        self::assertSame(self::FIND_ID, $tcgCard['findId']);

        // /api/match no longer writes to collection — assert no write happened
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $em->clear();
        /** @var User $freshUser */
        $freshUser = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        self::assertCount(0, $freshUser->getCards(), '/api/match must NOT add cards to collection; use /api/match/confirm for that');
    }

    /**
     * When MongoDB has no candidates, 'candidates' must be an empty array (never null).
     * null.length in JS would throw TypeError and break the UI silently.
     *
     * Uses deleteMany() rather than drop() to preserve the vector search index.
     * Must run last — leaves the collection empty.
     */
    public function testEmptyDatabaseReturnsEmptyCandidates(): void
    {
        // Boot the kernel first via createClient, then clear MongoDB
        $client = $this->createAuthenticatedClient();

        /** @var DocumentManager $dm */
        $dm = self::getContainer()->get(DocumentManager::class);
        $dm->getDocumentDatabase(TcgCardDocument::class)
            ->selectCollection('tcg_cards')
            ->deleteMany([]);
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        /** @var Response $response */
        $response = $client->getResponse();
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true);

        self::assertArrayHasKey('candidates', $data);
        self::assertSame([], $data['candidates'], 'Empty DB must return empty candidates array, never null');
    }

    public function testConfirmEndpointAddsCardToCollection(): void
    {
        $client = $this->createAuthenticatedClient();

        // Reset user's card collection so the count assertion starts from zero
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        /** @var User $user */
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        $user->getCards()->clear();
        $em->flush();

        $confirmBody = json_encode([
            'findId' => self::FIND_ID,
        ]);
        $client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/match/confirm',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
            ],
            $confirmBody !== false ? $confirmBody : ''
        );

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var Response $response */
        $response = $client->getResponse();
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true);

        self::assertArrayHasKey('tcgCard', $data);
        /** @var array<string, mixed> $tcgCard */
        $tcgCard = $data['tcgCard'];
        assert(isset($tcgCard['name'], $tcgCard['findId']));
        self::assertSame('Test Pikachu', $tcgCard['name']);
        self::assertSame(self::FIND_ID, $tcgCard['findId']);

        // Assert card was persisted to the user's collection
        $em->clear();
        /** @var User $freshUser */
        $freshUser = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        self::assertCount(1, $freshUser->getCards(), 'confirm endpoint must add the card to the user collection');
    }

    public function testConfirmEndpointReturns400WhenFindIdMissing(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/match/confirm',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
            ],
            '{}'
        );

        self::assertResponseStatusCodeSame(400);
    }

    public function testConfirmEndpointReturns404ForUnknownFindId(): void
    {
        $client = $this->createAuthenticatedClient();
        $notFoundBody = json_encode([
            'findId' => 'DOES-NOT-EXIST XR',
        ]);
        $client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/match/confirm',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
            ],
            $notFoundBody !== false ? $notFoundBody : ''
        );

        self::assertResponseStatusCodeSame(404);
    }

    public function testConfirmEndpointRejectsUnauthenticated(): void
    {
        $client = self::createClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match/confirm');

        self::assertResponseRedirects('/login');
    }

    /**
     * Creates a new test client with the seeded user already logged in.
     * Each test that requires authentication should call this instead of createClient().
     * Using one createClient() call per test avoids the "kernel already booted" exception.
     */
    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        /** @var User $user */
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        $client->loginUser($user);

        return $client;
    }

    private function createTestJpeg(): UploadedFile
    {
        $path = sys_get_temp_dir() . '/tcg_func_' . uniqid() . '.jpg';
        $img = imagecreatetruecolor(1, 1);
        \assert($img instanceof \GdImage);
        imagejpeg($img, $path);
        imagedestroy($img);

        return new UploadedFile($path, 'card.jpg', 'image/jpeg', null, true);
    }

    /**
     * Use ORM to remove the user so that the user_tcg_card join table rows are deleted
     * in the same unit of work (DQL DELETE skips lifecycle events and would leave orphans).
     */
    private static function cleanPostgres(EntityManagerInterface $em): void
    {
        /** @var User|null $user */
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        if ($user instanceof User) {
            $user->getCards()->clear();
            $em->flush();
            $em->remove($user);
            $em->flush();
        }

        $card = $em->getRepository(TcgCardEntity::class)->findOneBy([
            'findId' => self::FIND_ID,
        ]);
        if ($card !== null) {
            $em->remove($card);
            $em->flush();
        }
    }

    private static function cleanMongo(DocumentManager $dm): void
    {
        $db = $dm->getDocumentDatabase(TcgCardDocument::class);
        $db->selectCollection('tcg_cards')->drop();
        $db->selectCollection('match_query_results')->drop();
    }
}
