<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiMatchController;
use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Tests\Stub\FixedVectorizer;
use App\User\Entity\User;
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
    private const TEST_EMAIL = 'functional-test@example.com';
    private const FIND_ID = 'TEST-001 RR';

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

        static::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $dm = static::getContainer()->get(DocumentManager::class);
        assert($dm instanceof DocumentManager);

        static::cleanPostgres($em);
        static::cleanMongo($dm);
        sleep(2);

        // Seed Postgres: one test user + one TcgCard entity (controller looks this up after the MongoDB match)
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        assert($hasher instanceof UserPasswordHasherInterface);
        $user = new User();
        $user->setEmail(self::TEST_EMAIL);
        $user->setPassword($hasher->hashPassword($user, 'test-pass'));
        $user->setIsVerified(true);
        $em->persist($user);

        $card = (new TcgCardEntity())
            ->setName('Test Pikachu')
            ->setCardNumber('TEST-001')
            ->setRarity('RR')
            ->setFindId(self::FIND_ID)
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

        static::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        static::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $dm = static::getContainer()->get(DocumentManager::class);
        assert($dm instanceof DocumentManager);
        static::cleanPostgres($em);
        static::cleanMongo($dm);
        static::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    public function testUnauthenticatedIsRejected(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/match');

        $this->assertResponseRedirects('/login');
    }

    public function testMissingImageReturnsBadRequest(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('POST', '/api/match');

        $this->assertResponseStatusCodeSame(400);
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
        $client->request('POST', '/api/match', [], ['image' => $this->createTestJpeg()]);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/json');

        /** @var Response $response */
        $response = $client->getResponse();
        $data = json_decode((string) $response->getContent(), true);

        $this->assertArrayHasKey('candidates', $data, '"candidates" array is required by the JS doScan actor');
        $this->assertIsArray($data['candidates']);
        $this->assertNotEmpty($data['candidates'], 'A high-score match must appear in candidates');

        $first = $data['candidates'][0];
        $this->assertArrayHasKey('score', $first);
        $this->assertIsNumeric($first['score']);
        $this->assertGreaterThanOrEqual(0.85, $first['score']);
        $this->assertArrayHasKey('tcgCard', $first);
        $this->assertSame('Test Pikachu', $first['tcgCard']['name']);
        $this->assertSame(self::FIND_ID, $first['tcgCard']['findId']);

        // /api/match no longer writes to collection — assert no write happened
        $em = static::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $em->clear();
        /** @var User $freshUser */
        $freshUser = $em->getRepository(User::class)->findOneBy(['email' => self::TEST_EMAIL]);
        $this->assertCount(0, $freshUser->getCards(), '/api/match must NOT add cards to collection; use /api/match/confirm for that');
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
        $dm = static::getContainer()->get(DocumentManager::class);
        $dm->getDocumentDatabase(TcgCardDocument::class)
            ->selectCollection('tcg_cards')
            ->deleteMany([]);
        $client->request('POST', '/api/match', [], ['image' => $this->createTestJpeg()]);

        $this->assertResponseIsSuccessful();
        /** @var Response $response */
        $response = $client->getResponse();
        $data = json_decode((string) $response->getContent(), true);

        $this->assertArrayHasKey('candidates', $data);
        $this->assertSame([], $data['candidates'], 'Empty DB must return empty candidates array, never null');
    }

    public function testConfirmEndpointAddsCardToCollection(): void
    {
        $client = $this->createAuthenticatedClient();

        // Reset user's card collection so the count assertion starts from zero
        $em = static::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        /** @var User $user */
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::TEST_EMAIL]);
        $user->getCards()->clear();
        $em->flush();

        $client->request(
            'POST',
            '/api/match/confirm',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['findId' => self::FIND_ID]) ?: ''
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/json');

        /** @var Response $response */
        $response = $client->getResponse();
        $data = json_decode((string) $response->getContent(), true);

        $this->assertArrayHasKey('tcgCard', $data);
        $this->assertSame('Test Pikachu', $data['tcgCard']['name']);
        $this->assertSame(self::FIND_ID, $data['tcgCard']['findId']);

        // Assert card was persisted to the user's collection
        $em->clear();
        /** @var User $freshUser */
        $freshUser = $em->getRepository(User::class)->findOneBy(['email' => self::TEST_EMAIL]);
        $this->assertCount(1, $freshUser->getCards(), 'confirm endpoint must add the card to the user collection');
    }

    public function testConfirmEndpointReturns400WhenFindIdMissing(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(
            'POST',
            '/api/match/confirm',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}'
        );

        $this->assertResponseStatusCodeSame(400);
    }

    public function testConfirmEndpointReturns404ForUnknownFindId(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(
            'POST',
            '/api/match/confirm',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['findId' => 'DOES-NOT-EXIST XR']) ?: ''
        );

        $this->assertResponseStatusCodeSame(404);
    }

    public function testConfirmEndpointRejectsUnauthenticated(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/match/confirm');

        $this->assertResponseRedirects('/login');
    }

    /**
     * Creates a new test client with the seeded user already logged in.
     * Each test that requires authentication should call this instead of createClient().
     * Using one createClient() call per test avoids the "kernel already booted" exception.
     */
    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = static::createClient();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        /** @var User $user */
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::TEST_EMAIL]);
        $client->loginUser($user);

        return $client;
    }

    private function createTestJpeg(): UploadedFile
    {
        $path = sys_get_temp_dir() . '/tcg_func_' . uniqid() . '.jpg';
        $img = imagecreatetruecolor(1, 1);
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
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::TEST_EMAIL]);
        if ($user instanceof User) {
            $user->getCards()->clear();
            $em->flush();
            $em->remove($user);
            $em->flush();
        }

        $card = $em->getRepository(TcgCardEntity::class)->findOneBy(['findId' => self::FIND_ID]);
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
