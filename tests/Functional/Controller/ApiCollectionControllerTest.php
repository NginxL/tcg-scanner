<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiCollectionController;
use App\Controller\ApiMatchController;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(ApiCollectionController::class)]
#[UsesClass(User::class)]
final class ApiCollectionControllerTest extends WebTestCase
{
    private const string URL = '/api/collection/decrease';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private User $other;

    private TcgCard $alpha;

    private TcgCard $foreign;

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

        $this->owner = $this->createUser('undo-api-owner@example.com');
        $this->other = $this->createUser('undo-api-other@example.com');
        $this->alpha = $this->createCard('Sample Card Alpha', 'UNDO-A-001');
        $this->foreign = $this->createCard('Sample Card Foreign', 'UNDO-A-002');
        $this->em->flush();

        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->other, $this->foreign);

        $this->client->loginUser($this->owner);
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        \assert($tokenManager instanceof CsrfTokenManagerInterface);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->client->setServerParameter('HTTP_X_CSRF_TOKEN', $tokenManager->getToken(ApiMatchController::CSRF_TOKEN_ID)->getValue());
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testTakesBackOneCopyAndReportsTheRemainingQuantity(): void
    {
        $this->post($this->alpha->getFindId()?->value() ?? '');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertSame([
            'tcgCard' => [
                'name' => 'Sample Card Alpha',
                'findId' => 'UNDO-A-001 C',
                'quantity' => 1,
            ],
            'removed' => true,
        ], $this->json());
        self::assertSame(1, $this->quantity($this->owner, $this->alpha));
    }

    public function testTheLastCopyLeavesTheCollection(): void
    {
        $this->post('UNDO-A-001 C');
        $this->post('UNDO-A-001 C');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->quantityInAnswer());
        self::assertSame(0, $this->quantity($this->owner, $this->alpha), 'the entry is gone');
    }

    public function testACardTheUserDoesNotOwnIsNotChangedAndAnswered(): void
    {
        $this->post('UNDO-A-002 C');

        self::assertResponseIsSuccessful();
        $data = $this->json();
        self::assertFalse($data['removed'] ?? null);
        self::assertSame(0, $this->quantityInAnswer());
        self::assertSame(0, $this->quantity($this->owner, $this->foreign), 'no entry is created for the user');
        self::assertSame(1, $this->quantity($this->other, $this->foreign), 'the other user keeps their copy');
    }

    public function testUnknownCardIsNotFound(): void
    {
        $this->post('NOPE-999 C');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('{"error":"Card not found"}', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodyProvider(): iterable
    {
        yield 'empty body' => [''];
        yield 'not json' => ['nope'];
        yield 'no findId' => ['{"other":1}'];
        yield 'empty findId' => ['{"findId":""}'];
        yield 'numeric findId' => ['{"findId":123}'];
        yield 'array findId' => ['{"findId":["a"]}'];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBodyIsABadRequestAndChangesNothing(string $body): void
    {
        $this->client->request(Request::METHOD_POST, self::URL, [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('{"error":"findId is required"}', (string) $this->client->getResponse()->getContent());
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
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
        yield 'wrong token, same origin' => ['x', [
            'HTTP_ORIGIN' => 'http://localhost',
        ]];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('rejectedCsrfProvider')]
    public function testWithoutValidCsrfProtectionItIsForbiddenAndChangesNothing(string $token, array $server): void
    {
        if ($token !== '') {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }
        // Replaces the same-origin headers of setUp(); the user stays logged in
        $this->client->setServerParameters($server + [
            'CONTENT_TYPE' => 'application/json',
        ]);
        $this->client->request(Request::METHOD_POST, self::URL, [], [], [], '{"findId":"UNDO-A-001 C"}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('{"error":"Invalid CSRF token"}', (string) $this->client->getResponse()->getContent());
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testAnonymousUsersAreSentToTheLogin(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_POST, self::URL, [], [], [], '{"findId":"UNDO-A-001 C"}');

        self::assertResponseRedirects('/login');
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testOnlyPostIsAllowed(): void
    {
        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertResponseStatusCodeSame(405);
    }

    private function post(string $findId): void
    {
        $this->client->request(Request::METHOD_POST, self::URL, [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'findId' => $findId,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        \assert(\is_array($data));
        /** @var array<string, mixed> $data */

        return $data;
    }

    private function quantityInAnswer(): mixed
    {
        $card = $this->json()['tcgCard'] ?? null;

        return \is_array($card) ? ($card['quantity'] ?? null) : null;
    }

    private function quantity(User $user, TcgCard $card): int
    {
        return Sql::int($this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card',
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        ));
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

    private function createCard(string $name, string $number): TcgCard
    {
        $card = new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity('C'))
            ->setImage('https://example.com/card.jpg');
        $this->em->persist($card);

        return $card;
    }

    private function deleteFixtures(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'undo-api-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'UNDO-A-%\'');
        $this->em->clear();
    }
}
