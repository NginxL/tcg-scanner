<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\CardController;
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

#[CoversClass(CardController::class)]
#[UsesClass(User::class)]
final class CardControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private TcgCard $alpha;

    private TcgCard $beta;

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

        $this->owner = $this->createUser('card-web-owner@example.com');
        $game = new TcgGame()->setName('Card Web Game')->setLanguage('en')->setLogo('logo.png');
        $setOne = new TcgSet()->setName('Card Web Set One')->setCode('CD1');
        $setTwo = new TcgSet()->setName('Card Web Set Two')->setCode('CD2');
        $game->addSet($setOne);
        $game->addSet($setTwo);
        $this->em->persist($game);
        $this->em->persist($setOne);
        $this->em->persist($setTwo);
        $this->alpha = $this->createCard('Sample Card Alpha', 'CARD-W-001', 'C', $setOne);
        $this->beta = $this->createCard('Sample Card Beta', 'CARD-W-002', 'R', $setOne);
        $setTwo->addCard($this->alpha);
        $this->em->flush();

        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);

        $this->client->loginUser($this->owner);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testShowsTheCardWithItsSetsAndTheOwnedQuantity(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/card/' . $this->id($this->alpha));

        self::assertResponseIsSuccessful();
        self::assertSame('Sample Card Alpha', $this->text($crawler, 'card-name'));
        self::assertSame('CARD-W-001', $this->text($crawler, 'card-number'));
        self::assertSame('C', $this->text($crawler, 'card-rarity'));
        $sets = $this->text($crawler, 'card-sets');
        self::assertStringContainsString('Card Web Game (EN): Card Web Set One CD1', $sets);
        self::assertStringContainsString('Card Web Game (EN): Card Web Set Two CD2', $sets);
        self::assertSame('You own 2 copies.', $this->text($crawler, 'card-quantity'));
        self::assertSame('https://example.com/card.jpg', $crawler->filter('article img')->attr('src'));
    }

    public function testACardThatIsNotOwnedHasNoCollectionButtons(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/card/' . $this->id($this->beta));

        self::assertResponseIsSuccessful();
        self::assertSame('You do not own this card yet.', $this->text($crawler, 'card-quantity'));
        self::assertCount(0, $crawler->filter('main form'));
    }

    public function testTheFormsComeBackToTheCardAndTheRemoveFormAsksFirst(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/card/' . $this->id($this->alpha));
        $remove = $crawler->filter('form[action$="/remove"]');
        self::assertSame('confirm', $remove->attr('data-controller'));
        self::assertStringContainsString('Sample Card Alpha', (string) $remove->attr('data-confirm-message-value'));

        $this->client->submit($crawler->filter('form[action$="/increase"]')->form());

        self::assertResponseRedirects('/card/' . $this->id($this->alpha));
        self::assertSame(3, $this->quantity($this->alpha));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Added a copy of Sample Card Alpha. You now own 3.', $crawler->filter('.toast')->text());
    }

    public function testUnknownAndNonNumericIdsAreNotFound(): void
    {
        foreach (['/card/999999999', '/card/abc', '/card/-1', '/card/1.5', '/card/99999999999999999999', '/card/1234567890'] as $url) {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    public function testAnonymousUsersAreSentToTheLogin(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_GET, '/card/' . $this->id($this->alpha));

        self::assertResponseRedirects('/login');
    }

    public function testAnotherUsersCopiesAreNotShown(): void
    {
        $this->client->loginUser($this->createUser('card-web-other@example.com'));

        $crawler = $this->client->request(Request::METHOD_GET, '/card/' . $this->id($this->alpha));

        self::assertResponseIsSuccessful();
        self::assertSame('You do not own this card yet.', $this->text($crawler, 'card-quantity'));
    }

    public function testQueryCountDoesNotGrowWithTheCollection(): void
    {
        $url = '/card/' . $this->id($this->alpha);
        // The first profiled request would also count the queries of the fixtures
        $this->queryCount($url);
        $small = $this->queryCount($url);
        $set = $this->em->getRepository(TcgSet::class)->findOneBy([
            'code' => 'CD1',
        ]);
        \assert($set instanceof TcgSet);
        for ($i = 1; $i <= 30; ++$i) {
            $card = $this->createCard(sprintf('Bulk Card %02d', $i), sprintf('CARD-W-1%02d', $i), 'C', $set);
            $this->em->flush();
            $this->collection->add($this->owner, $card);
        }
        $large = $this->queryCount($url);

        self::assertSame($small, $large, 'no query per card in the collection');
        self::assertLessThanOrEqual(6, $large);
    }

    private function queryCount(string $url): int
    {
        $this->client->enableProfiler();
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function id(TcgCard $card): int
    {
        return $card->getId() ?? throw new \LogicException('The fixture card is not persisted.');
    }

    private function text(Crawler $crawler, string $testId): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($crawler->filter(sprintf('[data-testid=%s]', $testId))->text()));
    }

    private function quantity(TcgCard $card): int
    {
        return Sql::int($this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card',
            [
                'user' => $this->owner->getId(),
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
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'card-web-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'CARD-W-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE code IN (\'CD1\', \'CD2\')');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = \'Card Web Game\'');
        $this->em->clear();
    }
}
