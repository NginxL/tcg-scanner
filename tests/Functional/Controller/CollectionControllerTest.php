<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\CollectionController;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(CollectionController::class)]
#[UsesClass(User::class)]
final class CollectionControllerTest extends WebTestCase
{
    private const string OWNER_EMAIL = 'coll-web-owner@example.com';

    private const string OTHER_EMAIL = 'coll-web-other@example.com';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private User $other;

    private TcgCard $alpha;

    private TcgCard $beta;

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

        $this->owner = $this->createUser(self::OWNER_EMAIL);
        $this->other = $this->createUser(self::OTHER_EMAIL);
        $game = new TcgGame()->setName('Coll Web Game')->setLanguage('en')->setLogo('logo.png');
        $set = new TcgSet()->setName('Coll Web Set')->setCode('CW1');
        $game->addSet($set);
        $this->em->persist($game);
        $this->em->persist($set);
        $this->alpha = $this->createCard('Sample Card Alpha', 'COLL-W-001', 'C', $set);
        $this->beta = $this->createCard('Sample Card Beta', 'COLL-W-002', 'R', $set);
        $this->foreign = $this->createCard('Sample Card Foreign', 'COLL-W-003', 'R', $set);
        $this->em->flush();

        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->beta);
        $this->collection->add($this->other, $this->foreign);

        $this->client->loginUser($this->owner);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testShowsQuantitiesAndTotals(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/collection');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('2 distinct cards, 3 copies in total', $this->normalized($crawler->filter('[data-testid=collection-totals]')));
        self::assertCount(2, $crawler->filter('[data-card-id]'));
        self::assertStringContainsString('×2', $this->normalized($this->tile($crawler, $this->alpha)->filter('[data-testid=quantity]')));
        self::assertStringContainsString('×1', $this->normalized($this->tile($crawler, $this->beta)->filter('[data-testid=quantity]')));
        self::assertStringNotContainsString('Foreign', (string) $this->client->getResponse()->getContent(), 'another user\'s card never shows');
    }

    public function testEmptyCollectionShowsTheHint(): void
    {
        $this->client->loginUser($this->createUser('coll-web-empty@example.com'));

        $crawler = $this->client->request(Request::METHOD_GET, '/collection');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0 distinct cards, 0 copies', $this->normalized($crawler->filter('[data-testid=collection-totals]')));
        self::assertSelectorTextContains('h2', 'No cards yet');
        self::assertCount(0, $crawler->filter('form[role=search]'));
    }

    public function testIncreaseButtonAddsACopy(): void
    {
        $this->submit('/collection', $this->beta, 'increase');

        self::assertResponseRedirects('/collection');
        self::assertSame(2, $this->quantity($this->owner, $this->beta));
    }

    public function testDecreaseButtonRemovesACopyAndTheLastOneRemovesTheCard(): void
    {
        $this->submit('/collection', $this->alpha, 'decrease');
        self::assertResponseRedirects('/collection');
        self::assertSame(1, $this->quantity($this->owner, $this->alpha));

        $this->submit('/collection', $this->alpha, 'decrease');
        self::assertResponseRedirects('/collection');
        self::assertNull($this->quantity($this->owner, $this->alpha), 'decreasing at quantity 1 removes the card');
    }

    public function testRemoveButtonDeletesTheCardWithAllCopies(): void
    {
        $this->submit('/collection', $this->alpha, 'remove');

        self::assertResponseRedirects('/collection');
        self::assertNull($this->quantity($this->owner, $this->alpha));
        self::assertSame(1, $this->quantity($this->owner, $this->beta));
    }

    public function testEachChangeIsAnnouncedInAMessage(): void
    {
        $this->submit('/collection', $this->alpha, 'increase');
        self::assertStringContainsString('Added a copy of Sample Card Alpha. You now own 3.', $this->flash());

        $this->submit('/collection', $this->alpha, 'decrease');
        self::assertStringContainsString('Removed a copy of Sample Card Alpha. You now own 2.', $this->flash());

        $this->submit('/collection', $this->beta, 'decrease');
        self::assertStringContainsString('Removed Sample Card Beta from your collection.', $this->flash());

        $this->submit('/collection', $this->alpha, 'remove');
        self::assertStringContainsString('Removed Sample Card Alpha from your collection.', $this->flash());
    }

    public function testACardThatIsNotInTheCollectionProducesNoMessage(): void
    {
        foreach (['increase', 'decrease', 'remove'] as $action) {
            $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->foreign) . '/' . $action, [
                '_csrf_token' => $this->token(),
            ]);
            $this->client->followRedirect();
            self::assertSame('', $this->flash(), $action);
        }
    }

    public function testOnlyRemoveAsksForConfirmationAndTheTileLinksToTheCard(): void
    {
        $tile = $this->tile($this->client->request(Request::METHOD_GET, '/collection'), $this->alpha);

        $remove = $tile->filter('form[action$="/remove"]');
        self::assertSame('confirm', $remove->attr('data-controller'));
        self::assertStringContainsString('Sample Card Alpha', (string) $remove->attr('data-confirm-message-value'));
        self::assertSame('submit->confirm#ask', $remove->attr('data-action'));
        self::assertCount(0, $tile->filter('form[data-controller]:not([action$="/remove"])'), 'the other buttons act at once');
        self::assertSame('/card/' . $this->id($this->alpha), $tile->filter('h3 a')->attr('href'));
    }

    public function testTheCardPageFormsReturnToTheCardAndNothingElseIsTrusted(): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/decrease', [
            '_csrf_token' => $this->token(),
            'return' => CollectionController::RETURN_TO_CARD,
        ]);
        self::assertResponseRedirects('/card/' . $this->id($this->alpha));

        foreach (['https://evil.example/', '//evil.example', '/card/1', 'CARD', ''] as $target) {
            $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/increase', [
                '_csrf_token' => $this->token(),
                'return' => $target,
            ]);
            self::assertResponseRedirects('/collection', null, $target);
        }
    }

    public function testRedirectKeepsSearchFiltersAndPage(): void
    {
        $this->submit('/collection?q=sample&rarity=C&game=' . $this->gameId() . '&page=1', $this->alpha, 'increase');

        self::assertResponseRedirects('/collection?q=sample&game=' . $this->gameId() . '&rarity=C');
        self::assertSame(3, $this->quantity($this->owner, $this->alpha));
    }

    public function testRedirectDoesNotEchoGarbage(): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/increase', [
            '_csrf_token' => $this->token(),
            'q' => 'x',
            'game' => '1; DROP TABLE',
            'set' => ['a'],
            'rarity' => '',
            'page' => '3',
        ]);

        self::assertResponseRedirects('/collection?q=x&page=3');
    }

    public function testACardThatIsNotInTheCollectionIsNotChanged(): void
    {
        foreach (['increase', 'decrease', 'remove'] as $action) {
            $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->foreign) . '/' . $action, [
                '_csrf_token' => $this->token(),
            ]);
            self::assertResponseRedirects('/collection');
        }

        self::assertNull($this->quantity($this->owner, $this->foreign), 'no entry is created for the user');
        self::assertSame(1, $this->quantity($this->other, $this->foreign), 'the other user keeps their copy');
    }

    public function testUnknownCardIsNotFound(): void
    {
        $this->client->request(Request::METHOD_POST, '/collection/card/999999999/increase', [
            '_csrf_token' => $this->token(),
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testMalformedOrOversizedIdsAreNotFound(): void
    {
        foreach (['abc', '99999999999999999999', '1234567890'] as $id) {
            foreach (['increase', 'decrease', 'remove'] as $action) {
                $this->client->request(Request::METHOD_POST, sprintf('/collection/card/%s/%s', $id, $action), [
                    '_csrf_token' => $this->token(),
                ]);
                self::assertResponseStatusCodeSame(404, $id . ' ' . $action);
            }
        }
    }

    public function testRequestFromAnotherOriginIsForbiddenAndChangesNothing(): void
    {
        foreach (['increase', 'decrease', 'remove'] as $action) {
            $this->client->setServerParameter('HTTP_ORIGIN', 'https://evil.example');
            $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/' . $action, [
                '_csrf_token' => 'forged',
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testActionsRequirePost(): void
    {
        $this->client->request(Request::METHOD_GET, '/collection/card/' . $this->id($this->alpha) . '/remove');

        self::assertResponseStatusCodeSame(405);
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testAnonymousUsersCannotChangeACollection(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_POST, '/collection/card/' . $this->id($this->alpha) . '/remove');

        self::assertResponseRedirects('/login');
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testSearchAndFiltersNarrowTheListAndAreShareableAsGetParameters(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'q' => 'ALPHA',
        ]);
        self::assertSame(['Sample Card Alpha'], $this->tileNames($crawler));
        self::assertStringContainsString('1 card matches', $this->normalized($crawler->filter('[data-testid=collection-matches]')));
        self::assertStringContainsString('2 distinct cards, 3 copies', $this->normalized($crawler->filter('[data-testid=collection-totals]')), 'the header counts the whole collection');

        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'rarity' => 'R',
        ]);
        self::assertSame(['Sample Card Beta'], $this->tileNames($crawler));

        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'q' => 'sample',
            'rarity' => 'C',
            'game' => $this->gameId(),
        ]);
        self::assertSame(['Sample Card Alpha'], $this->tileNames($crawler));

        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'q' => 'zzz',
        ]);
        self::assertSelectorTextContains('h2', 'No matching cards');
        self::assertCount(0, $crawler->filter('[data-card-id]'));
    }

    public function testFilterFormOffersOnlyChoicesFromTheCollection(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/collection');

        $rarities = $crawler->filter('select[name=rarity] option')->each(static fn (Crawler $option): string => trim($option->text()));
        self::assertSame(['All rarities', 'C', 'R'], $rarities);
        $games = $crawler->filter('select[name=game] option')->each(static fn (Crawler $option): string => trim($option->text()));
        self::assertSame(['All games', 'Coll Web Game (EN)'], $games);
    }

    public function testPagination(): void
    {
        $this->addManyCards(30);

        $crawler = $this->client->request(Request::METHOD_GET, '/collection');
        self::assertCount(24, $crawler->filter('[data-card-id]'));
        self::assertSelectorTextContains('nav[aria-label="Collection pages"]', 'Page 1 of 2');

        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'page' => '2',
        ]);
        self::assertCount(8, $crawler->filter('[data-card-id]'));
        self::assertSelectorTextContains('nav[aria-label="Collection pages"]', 'Page 2 of 2');
        self::assertSame(
            '/collection?page=1',
            $crawler->filter('a[rel=prev]')->attr('href'),
        );

        $crawler = $this->client->request(Request::METHOD_GET, '/collection', [
            'page' => '99',
            'q' => 'bulk',
        ]);
        self::assertSelectorTextContains('nav[aria-label="Collection pages"]', 'Page 2 of 2');
        self::assertSame('/collection?q=bulk&page=1', $crawler->filter('a[rel=prev]')->attr('href'));
    }

    public function testQueryCountDoesNotGrowWithTheCollection(): void
    {
        $filtered = [
            'q' => 'sample',
            'game' => $this->gameId(),
            'rarity' => 'R',
        ];
        // The first profiled request would also count the queries of the fixtures above
        $this->queryCountOfListing([]);
        $small = [$this->queryCountOfListing([]), $this->queryCountOfListing($filtered)];
        $this->addManyCards(30);
        $large = [$this->queryCountOfListing([]), $this->queryCountOfListing($filtered)];

        self::assertSame($small, $large, 'no query per card');
        self::assertLessThanOrEqual(8, max($large));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function queryCountOfListing(array $parameters): int
    {
        $this->client->enableProfiler();
        $this->client->request(Request::METHOD_GET, '/collection', $parameters);
        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function addManyCards(int $count): void
    {
        $set = $this->em->getRepository(TcgSet::class)->findOneBy([
            'code' => 'CW1',
        ]);
        \assert($set instanceof TcgSet);
        for ($i = 1; $i <= $count; ++$i) {
            $card = $this->createCard(sprintf('Bulk Card %02d', $i), sprintf('COLL-W-1%02d', $i), 'C', $set);
            $this->em->flush();
            $this->collection->add($this->owner, $card);
        }
    }

    /**
     * Loads the page and submits the real form of one of the buttons on it.
     */
    private function submit(string $pageUrl, TcgCard $card, string $action): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, $pageUrl);
        $form = $this->tile($crawler, $card)->filter(sprintf('form[action$="/%s"]', $action))->form();
        $this->client->submit($form);
    }

    /**
     * The text of the flash message toasts of the page that was loaded last (the redirect target when there is one).
     */
    private function flash(): string
    {
        $crawler = $this->client->getResponse()->isRedirect() ? $this->client->followRedirect() : $this->client->getCrawler();

        return trim($crawler->filter('.toast')->count() > 0 ? $crawler->filter('.toast')->text() : '');
    }

    private function tile(Crawler $crawler, TcgCard $card): Crawler
    {
        $tile = $crawler->filter(sprintf('[data-card-id="%d"]', $card->getId()));
        self::assertCount(1, $tile);

        return $tile;
    }

    /**
     * @return list<string>
     */
    private function tileNames(Crawler $crawler): array
    {
        return $crawler->filter('[data-card-id] h3')->each(static fn (Crawler $name): string => trim($name->text()));
    }

    private function normalized(Crawler $crawler): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($crawler->text()));
    }

    private function token(): string
    {
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        \assert($tokenManager instanceof CsrfTokenManagerInterface);

        return $tokenManager->getToken(CollectionController::CSRF_TOKEN_ID)->getValue();
    }

    private function id(TcgCard $card): int
    {
        return $card->getId() ?? throw new \LogicException('The fixture card is not persisted.');
    }

    private function gameId(): int
    {
        $game = $this->em->getRepository(TcgGame::class)->findOneBy([
            'name' => 'Coll Web Game',
        ]);
        \assert($game instanceof TcgGame);

        return (int) $game->getId();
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
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'coll-web-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'COLL-W-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE code = \'CW1\'');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = \'Coll Web Game\'');
        $this->em->clear();
    }
}
