<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiMatchController;
use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\Budget\DailyRecognitionBudget;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\ChainRerankerFactory;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\SecondOpinion;
use App\TcgCardMatching\UseCase\ConfirmMatchUseCase;
use App\TcgCardMatching\UseCase\MatchCardUseCase;
use App\Tests\Stub\FixedVectorizer;
use App\Tests\Stub\ScriptedLlmPlatform;
use App\Tests\Stub\ScriptedReranker;
use App\Tests\Support\Sql;
use App\Tests\Support\StubbedLlmReranker;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(ApiMatchController::class)]
final class ApiMatchControllerTest extends WebTestCase
{
    private const string TEST_EMAIL = 'functional-test@example.com';

    private const string OTHER_EMAIL = 'functional-test-other@example.com';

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
            ->setName('Test Cinder Fox')
            ->setCardNumber(new CardNumber('TEST-001'))
            ->setRarity(new Rarity('RR'))
            ->setImage('https://example.com/card.jpg');
        $em->persist($card);
        $em->flush();

        // Seed MongoDB: document with the fixed vector so dot-product score ≈ 1.0
        $mongoCard = new TcgCardDocument(
            findId: self::FIND_ID,
            summary: 'Test Cinder Fox card',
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
        self::assertSame('Test Cinder Fox', $tcgCard['name']);
        self::assertSame(self::FIND_ID, $tcgCard['findId']);
        // The stored vector is the query vector (score 1.0) and nothing else is stored: clear enough to save
        self::assertArrayHasKey('autoSave', $data);
        self::assertTrue($data['autoSave'], 'The scan page saves a clear match on its own when "autoSave" is true');

        // /api/match no longer writes to collection — assert no write happened
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        self::assertSame(0, $this->copiesInCollection($em), '/api/match must NOT add cards to collection; use /api/match/confirm for that');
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
        self::assertArrayHasKey('autoSave', $data);
        self::assertFalse($data['autoSave'], 'Without a candidate there is nothing to save');
    }

    public function testConfirmEndpointAddsCardToCollection(): void
    {
        $client = $this->createAuthenticatedClient();

        // Reset user's card collection so the count assertion starts from zero
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $this->emptyCollection($em);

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
        assert(isset($tcgCard['name'], $tcgCard['findId'], $tcgCard['quantity']));
        self::assertSame('Test Cinder Fox', $tcgCard['name']);
        self::assertSame(self::FIND_ID, $tcgCard['findId']);

        // Assert card was persisted to the user's collection
        self::assertSame(1, $this->copiesInCollection($em), 'confirm endpoint must add the card to the user collection');
        self::assertSame(1, $tcgCard['quantity'], 'the response reports the quantity after the change');
    }

    public function testConfirmingTheSameCardAgainAddsACopy(): void
    {
        $client = $this->createAuthenticatedClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $this->emptyCollection($em);

        $quantities = [];
        foreach ([1, 2] as $ignored) {
            $client->request(
                \Symfony\Component\HttpFoundation\Request::METHOD_POST,
                '/api/match/confirm',
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                ],
                '{"findId":"' . self::FIND_ID . '"}'
            );
            self::assertResponseIsSuccessful();
            /** @var array{tcgCard: array{name: string, findId: string, quantity: int}} $data */
            $data = json_decode((string) $client->getResponse()->getContent(), true);
            $quantities[] = $data['tcgCard']['quantity'];
        }

        self::assertSame([1, 2], $quantities);
        self::assertSame(2, $this->copiesInCollection($em));
        $rows = $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM user_tcg_card WHERE user_id IN (SELECT id FROM "user" WHERE email = :email)',
            [
                'email' => self::TEST_EMAIL,
            ],
        );
        self::assertSame(1, Sql::int($rows), 'the card stays a single collection entry');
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidConfirmBodyProvider(): iterable
    {
        yield 'array findId' => ['{"findId":["a"]}'];
        yield 'integer findId' => ['{"findId":5}'];
        yield 'null findId' => ['{"findId":null}'];
        yield 'not an object' => ['"text"'];
        yield 'invalid json' => ['{'];
    }

    #[DataProvider('invalidConfirmBodyProvider')]
    public function testConfirmEndpointReturns400ForInvalidFindId(string $body): void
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
            $body
        );

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('content-type', 'application/json');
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

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function rejectedCsrfProvider(): iterable
    {
        yield 'no token, same origin' => ['', [
            'HTTP_ORIGIN' => 'http://localhost',
        ]];
        yield 'token, no origin information' => ['csrf-token', []];
        yield 'token, foreign Origin' => ['csrf-token', [
            'HTTP_ORIGIN' => 'https://evil.example',
        ]];
        yield 'token, cross-site fetch metadata' => ['csrf-token', [
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_ORIGIN' => 'http://localhost',
        ]];
        yield 'wrong token, same origin' => ['x', [
            'HTTP_ORIGIN' => 'http://localhost',
        ]];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('rejectedCsrfProvider')]
    public function testMatchWithoutValidCsrfProtectionIsForbidden(string $token, array $server): void
    {
        $client = $this->createAuthenticatedClient(false);
        if ($token !== '') {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ], $server);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertSame('{"error":"Invalid CSRF token"}', (string) $client->getResponse()->getContent());
    }

    public function testConfirmWithoutValidCsrfProtectionIsForbiddenAndAddsNothing(): void
    {
        $client = $this->createAuthenticatedClient(false);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $this->emptyCollection($em);

        $client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/match/confirm',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'https://evil.example',
                'HTTP_X_CSRF_TOKEN' => 'csrf-token',
            ],
            '{"findId":"' . self::FIND_ID . '"}'
        );

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertSame(0, $this->copiesInCollection($em));
    }

    public function testConfirmEndpointRejectsUnauthenticated(): void
    {
        $client = self::createClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match/confirm');

        self::assertResponseRedirects('/login');
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function invalidUploadProvider(): iterable
    {
        yield 'html disguised as jpeg' => ['<html><script>alert(1)</script></html>', 'card.jpg', 415];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'card.svg', 415];
        yield 'php script' => ['<?php echo 1;', 'card.php', 415];
        yield 'oversized jpeg' => [self::jpegBytes() . str_repeat("\0", 5 * 1024 * 1024), 'card.jpg', 413];
    }

    #[DataProvider('invalidUploadProvider')]
    public function testInvalidUploadIsRejectedWithJsonError(string $bytes, string $filename, int $expectedStatus): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createUpload($bytes, $filename),
        ]);

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame($expectedStatus, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertArrayHasKey('error', $data);
    }

    public function testPngUploadIsAccepted(): void
    {
        $path = sys_get_temp_dir() . '/tcg_func_' . uniqid() . '.png';
        $img = imagecreatetruecolor(1, 1);
        \assert($img instanceof \GdImage);
        imagepng($img, $path);
        imagedestroy($img);

        $client = $this->createAuthenticatedClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => new UploadedFile($path, 'card.png', 'image/png', null, true),
        ]);

        self::assertResponseIsSuccessful();
    }

    /**
     * The upload must be analysed and discarded: a scan writes no document to MongoDB at all.
     */
    public function testScanWritesNoMatchResultDocument(): void
    {
        $client = $this->createAuthenticatedClient();
        /** @var DocumentManager $dm */
        $dm = self::getContainer()->get(DocumentManager::class);
        $database = $dm->getDocumentDatabase(TcgCardDocument::class);
        $database->selectCollection('MatchQueryResult')->drop();

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);
        self::assertResponseIsSuccessful();

        $names = [];
        foreach ($database->listCollectionNames() as $name) {
            $names[] = $name;
        }
        self::assertNotContains('MatchQueryResult', $names);
    }

    /**
     * Quota is per user: user A exhausting the limit must not block user B sharing the same client IP.
     */
    public function testRateLimitIsKeyedByUserNotByIp(): void
    {
        $client = $this->createAuthenticatedClient();
        // Keep the kernel (and with it the in-memory limiter state) between requests
        $client->disableReboot();

        for ($i = 0; $i < 20; ++$i) {
            $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
                'image' => $this->createTestJpeg(),
            ]);
            self::assertResponseIsSuccessful();
        }

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);
        self::assertResponseStatusCodeSame(429);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $other = new User();
        $other->setEmail(new Email(self::OTHER_EMAIL));
        $other->setPassword('x');
        $other->setIsVerified(true);
        $em->persist($other);
        $em->flush();

        try {
            $client->loginUser($other);
            $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
                'image' => $this->createTestJpeg(),
            ], [
                'REMOTE_ADDR' => '127.0.0.1',
            ]);
            self::assertResponseIsSuccessful('a second user from the same IP has its own quota');
        } finally {
            $em->clear();
            $persisted = $em->getRepository(User::class)->findOneBy([
                'email' => self::OTHER_EMAIL,
            ]);
            if ($persisted instanceof User) {
                $em->remove($persisted);
                $em->flush();
            }
        }
    }

    /**
     * Requests rejected by validation do not consume the budget (limit 1): the first valid scan after them still
     * works, the next one is refused with 503 and Retry-After, and a scan page can tell it from a failure.
     */
    public function testUsedUpDailyBudgetAnswersServiceUnavailableWithRetryAfter(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useDailyLimit(1);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match');
        self::assertResponseStatusCodeSame(400);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);
        self::assertResponseIsSuccessful();

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);
        self::assertResponseStatusCodeSame(503);
        self::assertSame('{"error":"The daily recognition budget is used up"}', $client->getResponse()->getContent());
        self::assertGreaterThan(23 * 3600, (int) $client->getResponse()->headers->get('Retry-After'));
    }

    /**
     * The per-user limit is checked first: its rejections never reach (and never consume) the daily budget.
     */
    public function testPerUserRateLimitRejectionsDoNotConsumeTheDailyBudget(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useDailyLimit(20);

        for ($i = 0; $i < 20; ++$i) {
            $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
                'image' => $this->createTestJpeg(),
            ]);
            self::assertResponseIsSuccessful();
        }

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);
        self::assertResponseStatusCodeSame(429);
    }

    public function testDisabledDailyBudgetNeverRefuses(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useDailyLimit(0);

        for ($i = 0; $i < 3; ++$i) {
            $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
                'image' => $this->createTestJpeg(),
            ]);
            self::assertResponseIsSuccessful();
        }
    }

    public function testMatchFailureDoesNotLeakInternalDetails(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $matcher = new class() implements CardMatcherInterface {
            public function match(MatchQuery $query): array
            {
                throw new \RuntimeException('mongodb://root:s3cr3t@mongodb:27017 refused connection');
            }
        };
        self::getContainer()->set(MatchCardUseCase::class, new MatchCardUseCase($matcher, self::createStub(TcgCardRepositoryInterface::class), new MatchPolicy()));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        $this->assertGenericServerError($client);
    }

    public function testRecognitionFailureAnswersBadGatewayWithoutDetails(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $matcher = new class() implements CardMatcherInterface {
            public function match(MatchQuery $query): array
            {
                throw VectorizationFailedException::fromPrevious('Failed to vectorize', new \RuntimeException('Voyage key abc rejected'));
            }
        };
        self::getContainer()->set(MatchCardUseCase::class, new MatchCardUseCase($matcher, self::createStub(TcgCardRepositoryInterface::class), new MatchPolicy()));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseStatusCodeSame(502);
        $content = (string) $client->getResponse()->getContent();
        self::assertSame('{"error":"The recognition service is unavailable"}', $content);
        self::assertStringNotContainsString('abc', $content);
    }

    public function testConfirmFailureDoesNotLeakInternalDetails(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findOneBy')->willThrowException(new \RuntimeException('SQLSTATE[08006] host=database password=s3cr3t'));
        self::getContainer()->set(ConfirmMatchUseCase::class, new ConfirmMatchUseCase($repository, self::createStub(CollectionEntryRepositoryInterface::class)));

        $client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/match/confirm',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
            ],
            '{"findId":"TEST-001 RR"}'
        );

        $this->assertGenericServerError($client);
    }

    /**
     * @return iterable<string, array{list<float>, bool}>
     */
    public static function scoresAndTheirDecision(): iterable
    {
        yield 'clear winner, weak runner-up' => [[0.97, 0.86], true];
        yield 'close runner-up' => [[0.97, 0.96], false];
        yield 'single weak match' => [[0.88], false];
        yield 'single clear match' => [[0.97], true];
    }

    /**
     * @param list<float> $scores
     */
    #[DataProvider('scoresAndTheirDecision')]
    public function testTheAnswerCarriesTheDecisionToSaveOnItsOwn(array $scores, bool $autoSave): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useCandidates($scores);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        /** @var array{candidates: list<array{score: float, tcgCard: array{name: string, findId: string}}>, autoSave: bool} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame($autoSave, $data['autoSave']);
        self::assertSame($scores, array_column($data['candidates'], 'score'), 'every candidate above the minimum is returned, best first');
        $first = $data['candidates'][0] ?? self::fail('No candidate');
        self::assertSame('Sample Card 0', $first['tcgCard']['name']);
        self::assertSame('SAMPLE-0 R', $first['tcgCard']['findId']);
        self::assertSame(['candidates', 'autoSave'], array_keys($data), 'the existing fields stay, "autoSave" is the one new field');
    }

    public function testAtMostFiveCandidatesAreReturnedAndLowScoresAreCut(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useCandidates([0.99, 0.95, 0.93, 0.91, 0.89, 0.87, 0.85, 0.60]);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        /** @var array{candidates: list<array{score: float}>, autoSave: bool} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame([0.99, 0.95, 0.93, 0.91, 0.89], array_column($data['candidates'], 'score'));
        self::assertTrue($data['autoSave']);
    }

    public function testScoresAtOrBelowTheMinimumAreNoMatch(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useCandidates([0.85, 0.80]);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('{"candidates":[],"autoSave":false}', $client->getResponse()->getContent());
    }

    public function testASecondOpinionThatPicksMovesItsCandidateToTheFrontAndTheAnswerNamesIt(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useCandidates([0.97, 0.96, 0.90], new SecondOpinion(new ScriptedReranker(['SAMPLE-2 R'], 'ocr'), new RerankSettings('ocr')));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        /** @var array{candidates: list<array{score: float, tcgCard: array{findId: string}}>, autoSave: bool, secondOpinion: array{source: string, picked: bool}} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['SAMPLE-2 R', 'SAMPLE-0 R', 'SAMPLE-1 R'], array_map(static fn (array $c): string => $c['tcgCard']['findId'], $data['candidates']));
        self::assertTrue($data['autoSave']);
        self::assertSame([
            'source' => 'ocr',
            'picked' => true,
        ], $data['secondOpinion']);
        self::assertSame(['candidates', 'autoSave', 'secondOpinion'], array_keys($data));
    }

    public function testASecondOpinionThatIsNotSureIsReportedAndChangesNothing(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $this->useCandidates([0.97, 0.96], new SecondOpinion(new ScriptedReranker([null], 'ocr'), new RerankSettings('ocr')));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        /** @var array{candidates: list<array{score: float}>, autoSave: bool, secondOpinion: array{source: string, picked: bool}} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame([0.97, 0.96], array_column($data['candidates'], 'score'));
        self::assertFalse($data['autoSave']);
        self::assertSame([
            'source' => 'ocr',
            'picked' => false,
        ], $data['secondOpinion']);
    }

    public function testTheLlmSecondOpinionWorksThroughTheChainAndNamesItsModel(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $platform = new ScriptedLlmPlatform([
            StubbedLlmReranker::MODEL => '{"findId": "SAMPLE-2 R", "reason": "same artwork"}',
        ]);
        $chain = new ChainRerankerFactory(
            new RerankSettings('llm'),
            new ServiceLocator([
                'llm' => static fn (): CandidateRerankerInterface => StubbedLlmReranker::over($platform),
            ]),
            new NullLogger(),
        )->create();
        $this->useCandidates([0.97, 0.96, 0.90], new SecondOpinion($chain, new RerankSettings('llm')));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseIsSuccessful();
        /** @var array{candidates: list<array{tcgCard: array{findId: string}}>, autoSave: bool, secondOpinion: array{source: string, picked: bool}} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('SAMPLE-2 R', array_column(array_column($data['candidates'], 'tcgCard'), 'findId')[0] ?? null);
        self::assertTrue($data['autoSave']);
        self::assertSame([
            'source' => 'llm:openrouter:' . StubbedLlmReranker::MODEL,
            'picked' => true,
        ], $data['secondOpinion']);
        self::assertSame([StubbedLlmReranker::MODEL], $platform->asked());
    }

    public function testAClearMatchHasNoSecondOpinionField(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->disableReboot();
        $reranker = new ScriptedReranker(['SAMPLE-1 R']);
        $this->useCandidates([0.97, 0.86], new SecondOpinion($reranker, new RerankSettings('ocr')));

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/match', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertSame('{"candidates":[{"score":0.97,"tcgCard":{"name":"Sample Card 0","findId":"SAMPLE-0 R"}},{"score":0.86,"tcgCard":{"name":"Sample Card 1","findId":"SAMPLE-1 R"}}],"autoSave":true}', $client->getResponse()->getContent());
        self::assertSame([], $reranker->asked());
    }

    /**
     * Replaces the use case with one whose matcher returns candidates with these scores (cards "Sample Card 0", ...).
     *
     * @param list<float> $scores
     */
    private function useCandidates(array $scores, ?SecondOpinion $secondOpinion = null): void
    {
        $candidates = [];
        $cards = [];
        foreach ($scores as $index => $score) {
            $card = new TcgCardEntity()
                ->setName('Sample Card ' . $index)
                ->setCardNumber(new CardNumber('SAMPLE-' . $index))
                ->setRarity(new Rarity('R'));
            $cards[] = $card;
            $candidate = new MatchCandidate();
            $candidate->score = $score;
            $candidate->tcgCard = new TcgCardDocument('SAMPLE-' . $index . ' R', 'Sample Card ' . $index, []);
            $candidates[] = $candidate;
        }
        $matcher = new readonly class($candidates) implements CardMatcherInterface {
            /**
             * @param list<MatchCandidate> $candidates
             */
            public function __construct(
                private array $candidates,
            ) {
            }

            public function match(MatchQuery $query): array
            {
                return $this->candidates;
            }
        };
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturn($cards);
        self::getContainer()->set(MatchCardUseCase::class, new MatchCardUseCase($matcher, $repository, new MatchPolicy(), $secondOpinion));
    }

    private function assertGenericServerError(KernelBrowser $client): void
    {
        self::assertResponseStatusCodeSame(500);
        self::assertResponseHeaderSame('content-type', 'application/json');
        $content = (string) $client->getResponse()->getContent();
        self::assertSame('{"error":"Internal server error"}', $content);
        self::assertStringNotContainsString('s3cr3t', $content);
    }

    private static function jpegBytes(): string
    {
        $img = imagecreatetruecolor(1, 1);
        \assert($img instanceof \GdImage);
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    private function createUpload(string $bytes, string $filename): UploadedFile
    {
        $path = sys_get_temp_dir() . '/tcg_func_' . uniqid() . '_' . $filename;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $filename, 'image/jpeg', null, true);
    }

    /**
     * Replaces the use case with one that has a real daily budget of the given size (0 = cap disabled).
     */
    private function useDailyLimit(int $limit): void
    {
        $factory = new RateLimiterFactory([
            'id' => 'voyage_daily',
            'policy' => 'fixed_window',
            'limit' => max(1, $limit),
            'interval' => '1 day',
        ], new InMemoryStorage());
        $handler = new MatchQueryHandler(
            new FixedVectorizer(),
            self::getContainer()->get(DocumentManager::class),
            new NullLogger(),
            new DailyRecognitionBudget($factory, $limit, new NullLogger()),
            new MatchPolicy(),
        );
        self::getContainer()->set(MatchCardUseCase::class, new MatchCardUseCase($handler, self::getContainer()->get(TcgCardRepositoryInterface::class), new MatchPolicy()));
    }

    /**
     * Creates a new test client with the seeded user already logged in.
     * Each test that requires authentication should call this instead of createClient().
     * Using one createClient() call per test avoids the "kernel already booted" exception.
     * By default the client behaves like the scan page: same-origin request carrying the CSRF header.
     */
    private function createAuthenticatedClient(bool $withCsrf = true): KernelBrowser
    {
        $client = self::createClient();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        /** @var User $user */
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);
        $client->loginUser($user);

        if ($withCsrf) {
            $tokenManager = self::getContainer()->get('security.csrf.token_manager');
            \assert($tokenManager instanceof CsrfTokenManagerInterface);
            $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
            $client->setServerParameter('HTTP_X_CSRF_TOKEN', $tokenManager->getToken(ApiMatchController::CSRF_TOKEN_ID)->getValue());
        }

        return $client;
    }

    private function emptyCollection(EntityManagerInterface $em): void
    {
        $em->getConnection()->executeStatement(
            'DELETE FROM user_tcg_card WHERE user_id IN (SELECT id FROM "user" WHERE email = :email)',
            [
                'email' => self::TEST_EMAIL,
            ],
        );
    }

    /**
     * Number of copies the test user owns, read with plain SQL (not through the entity manager's identity map).
     */
    private function copiesInCollection(EntityManagerInterface $em): int
    {
        return Sql::int($em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM user_tcg_card WHERE user_id IN (SELECT id FROM "user" WHERE email = :email)',
            [
                'email' => self::TEST_EMAIL,
            ],
        ));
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
     * Remove the user through the ORM; the collection rows follow through ON DELETE CASCADE.
     */
    private static function cleanPostgres(EntityManagerInterface $em): void
    {
        foreach ([self::TEST_EMAIL, self::OTHER_EMAIL] as $email) {
            /** @var User|null $user */
            $user = $em->getRepository(User::class)->findOneBy([
                'email' => $email,
            ]);
            if ($user instanceof User) {
                $em->remove($user);
                $em->flush();
            }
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
    }
}
