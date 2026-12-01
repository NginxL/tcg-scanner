<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Collection\CollectionFilter;
use App\User\Entity\CollectionEntry;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepository;
use App\User\Repository\CollectionEntryRepositoryInterface;
use App\User\ValueObject\Email;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(CollectionEntryRepository::class)]
#[CoversClass(CollectionEntry::class)]
#[CoversClass(CollectionFilter::class)]
#[UsesClass(User::class)]
final class CollectionEntryRepositoryTest extends KernelTestCase
{
    private const string OWNER_EMAIL = 'coll-repo-owner@example.com';

    private const string OTHER_EMAIL = 'coll-repo-other@example.com';

    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private User $other;

    private TcgCard $alpha;

    private TcgCard $beta;

    private TcgCard $gamma;

    private TcgCard $delta;

    private TcgGame $gameA;

    private TcgGame $gameB;

    private TcgSet $setA1;

    private TcgSet $setA2;

    private TcgSet $setB1;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $collection = self::getContainer()->get(CollectionEntryRepositoryInterface::class);
        \assert($collection instanceof CollectionEntryRepositoryInterface);
        $this->em = $em;
        $this->collection = $collection;
        $this->deleteFixtures();

        $this->owner = $this->createUser(self::OWNER_EMAIL);
        $this->other = $this->createUser(self::OTHER_EMAIL);

        $this->gameA = $this->createGame('Coll Game A');
        $this->gameB = $this->createGame('Coll Game B');
        $this->setA1 = $this->createSet($this->gameA, 'Coll Set A1', 'CA1');
        $this->setA2 = $this->createSet($this->gameA, 'Coll Set A2', 'CA2');
        $this->setB1 = $this->createSet($this->gameB, 'Coll Set B1', 'CB1');

        $this->alpha = $this->createCard('Sample Card Alpha', 'COLL-A-001', 'C', $this->setA1, $this->setA2);
        $this->beta = $this->createCard('Sample Card Beta', 'COLL-A-002', 'R', $this->setA1);
        $this->gamma = $this->createCard('Sample Card 100% Gamma', 'COLL-B-001', 'C', $this->setB1);
        $this->delta = $this->createCard('Sample Card Delta', 'COLL-A-003', 'R', $this->setA1);
        $this->em->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testAddCreatesTheEntryAndThenCountsCopies(): void
    {
        self::assertSame(1, $this->collection->add($this->owner, $this->alpha));
        self::assertSame(2, $this->collection->add($this->owner, $this->alpha));
        self::assertSame(3, $this->collection->add($this->owner, $this->alpha));

        self::assertSame(3, $this->quantity($this->owner, $this->alpha));
        self::assertSame(1, $this->rowCount($this->owner));
        self::assertNull($this->quantity($this->other, $this->alpha), 'another user is not affected');
    }

    public function testAddStoresTheTimeOfTheFirstCopyInUtc(): void
    {
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);

        $addedAt = $this->connection()->fetchOne(
            'SELECT added_at FROM user_tcg_card WHERE user_id = :user',
            [
                'user' => $this->owner->getId(),
            ],
        );
        self::assertIsString($addedAt);
        $age = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->getTimestamp()
            - new \DateTimeImmutable($addedAt, new \DateTimeZone('UTC'))->getTimestamp();
        self::assertGreaterThanOrEqual(0, $age);
        self::assertLessThan(120, $age, 'added_at is the current time in UTC, not in the server time zone');
    }

    public function testIncreaseNeverCreatesAnEntry(): void
    {
        self::assertSame(0, $this->collection->increase($this->owner, $this->alpha));
        self::assertSame(0, $this->rowCount($this->owner));

        $this->collection->add($this->owner, $this->alpha);
        self::assertSame(2, $this->collection->increase($this->owner, $this->alpha));
        self::assertSame(2, $this->quantity($this->owner, $this->alpha));
    }

    public function testDecreaseRemovesTheLastCopyAndLeavesOtherEntriesAlone(): void
    {
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->beta);
        $this->collection->add($this->other, $this->alpha);

        self::assertSame(1, $this->collection->decrease($this->owner, $this->alpha));
        self::assertSame(1, $this->quantity($this->owner, $this->alpha));

        self::assertSame(0, $this->collection->decrease($this->owner, $this->alpha));
        self::assertNull($this->quantity($this->owner, $this->alpha), 'quantity 1 minus one removes the entry');
        self::assertSame(1, $this->quantity($this->owner, $this->beta));
        self::assertSame(1, $this->quantity($this->other, $this->alpha), 'another user keeps their copy');
    }

    public function testDecreaseOfACardThatIsNotOwnedChangesNothing(): void
    {
        $this->collection->add($this->other, $this->alpha);

        self::assertSame(0, $this->collection->decrease($this->owner, $this->alpha));
        self::assertSame(1, $this->quantity($this->other, $this->alpha));
    }

    public function testRemoveDeletesAllCopiesOfOnlyThatUsersEntry(): void
    {
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->other, $this->alpha);

        $this->collection->remove($this->owner, $this->alpha);

        self::assertNull($this->quantity($this->owner, $this->alpha));
        self::assertSame(1, $this->quantity($this->other, $this->alpha));
    }

    public function testDeletingTheCardOrTheUserRemovesTheEntries(): void
    {
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->beta);

        $this->em->remove($this->alpha);
        $this->em->flush();
        self::assertSame(1, $this->rowCount($this->owner));

        $this->em->remove($this->owner);
        $this->em->flush();
        self::assertSame(0, Sql::int($this->connection()->fetchOne('SELECT COUNT(*) FROM user_tcg_card WHERE tcg_card_id = :card', [
            'card' => $this->beta->getId(),
        ])));
    }

    public function testTotalsCountDistinctCardsAndCopiesOfOneUser(): void
    {
        $this->fillCollection();

        $totals = $this->collection->totals($this->owner);
        self::assertSame(3, $totals->distinctCards);
        self::assertSame(4, $totals->copies);

        $empty = $this->collection->totals($this->createUser('coll-repo-empty@example.com'));
        self::assertSame(0, $empty->distinctCards);
        self::assertSame(0, $empty->copies);
    }

    public function testFindPageListsOnlyTheUsersOwnCardsSortedByName(): void
    {
        $this->fillCollection();

        $page = $this->collection->findPage($this->owner, new CollectionFilter(), 1, 10);

        self::assertSame(3, $page->total);
        self::assertSame(
            ['Sample Card 100% Gamma', 'Sample Card Alpha', 'Sample Card Beta'],
            $this->names($page->entries),
        );
        self::assertSame([1, 2, 1], array_map(static fn (CollectionEntry $e): int => $e->getQuantity(), $page->entries));
    }

    public function testSearchIsCaseInsensitiveAndMatchesNameOrCardNumber(): void
    {
        $this->fillCollection();

        self::assertSame(['Sample Card Alpha'], $this->names($this->search(new CollectionFilter('aLPh'))));
        self::assertSame(['Sample Card Beta'], $this->names($this->search(new CollectionFilter('coll-a-002'))));
        self::assertSame(['Sample Card Alpha', 'Sample Card Beta'], $this->names($this->search(new CollectionFilter('COLL-A-'))));
        self::assertSame([], $this->names($this->search(new CollectionFilter('delta'))), 'a card that is not owned never shows');
    }

    public function testLikeCharactersInTheSearchMatchLiterally(): void
    {
        $this->fillCollection();

        self::assertSame(['Sample Card 100% Gamma'], $this->names($this->search(new CollectionFilter('100%'))));
        self::assertSame([], $this->names($this->search(new CollectionFilter('%%x'))));
        self::assertSame([], $this->names($this->search(new CollectionFilter('Sample_Card'))));
    }

    public function testFiltersByGameSetAndRarityCombineWithAnd(): void
    {
        $this->fillCollection();
        $gameId = $this->gameA->getId();
        $setA1Id = $this->setA1->getId();
        $setB1Id = $this->setB1->getId();

        self::assertSame(['Sample Card Alpha', 'Sample Card Beta'], $this->names($this->search(new CollectionFilter(gameId: $gameId))));
        self::assertSame(['Sample Card Beta'], $this->names($this->search(new CollectionFilter(gameId: $gameId, rarity: 'R'))));
        self::assertSame(['Sample Card 100% Gamma'], $this->names($this->search(new CollectionFilter(setId: $setB1Id))));
        self::assertSame(['Sample Card 100% Gamma', 'Sample Card Alpha'], $this->names($this->search(new CollectionFilter(rarity: 'C'))));
        self::assertSame(['Sample Card Alpha'], $this->names($this->search(new CollectionFilter('sample', $gameId, $setA1Id, 'C'))));
        self::assertSame([], $this->names($this->search(new CollectionFilter(gameId: $gameId, setId: $setB1Id))), 'the set belongs to another game');
    }

    public function testACardInSeveralSetsIsListedOnce(): void
    {
        $this->fillCollection();

        $page = $this->collection->findPage($this->owner, new CollectionFilter(gameId: $this->gameA->getId()), 1, 10);

        self::assertSame(2, $page->total);
        self::assertSame(['Sample Card Alpha', 'Sample Card Beta'], $this->names($page->entries));
        self::assertSame(
            ['Sample Card Alpha'],
            $this->names($this->search(new CollectionFilter(setId: $this->setA2->getId()))),
        );
    }

    public function testPagination(): void
    {
        $this->fillCollection();
        $filter = new CollectionFilter();

        $first = $this->collection->findPage($this->owner, $filter, 1, 2);
        self::assertSame(3, $first->total);
        self::assertSame(2, $first->pageCount());
        self::assertCount(2, $first->entries);
        self::assertFalse($first->hasPrevious());
        self::assertTrue($first->hasNext());

        $second = $this->collection->findPage($this->owner, $filter, 2, 2);
        self::assertSame(['Sample Card Beta'], $this->names($second->entries));
        self::assertTrue($second->hasPrevious());
        self::assertFalse($second->hasNext());

        $beyond = $this->collection->findPage($this->owner, $filter, 99, 2);
        self::assertSame(2, $beyond->page, 'a page past the end shows the last page');
        self::assertSame(['Sample Card Beta'], $this->names($beyond->entries));

        $below = $this->collection->findPage($this->owner, $filter, -4, 2);
        self::assertSame(1, $below->page);

        $nothing = $this->collection->findPage($this->owner, new CollectionFilter('no such card'), 3, 2);
        self::assertSame([], $nothing->entries);
        self::assertSame(1, $nothing->page);
        self::assertSame(1, $nothing->pageCount());
    }

    public function testFilterOptionsListOnlyWhatTheUserOwns(): void
    {
        $this->fillCollection();
        $this->collection->add($this->other, $this->delta);

        $owner = $this->collection->filterOptions($this->owner);
        self::assertSame([
            (int) $this->gameA->getId() => 'Coll Game A (EN)',
            (int) $this->gameB->getId() => 'Coll Game B (EN)',
        ], $owner->games);
        self::assertSame([
            (int) $this->setA1->getId() => 'Coll Set A1 (CA1)',
            (int) $this->setA2->getId() => 'Coll Set A2 (CA2)',
            (int) $this->setB1->getId() => 'Coll Set B1 (CB1)',
        ], $owner->sets);
        self::assertSame(['C', 'R'], $owner->rarities);

        $other = $this->collection->filterOptions($this->other);
        self::assertSame([
            (int) $this->gameA->getId() => 'Coll Game A (EN)',
        ], $other->games);
        self::assertSame([
            (int) $this->setA1->getId() => 'Coll Set A1 (CA1)',
        ], $other->sets);
        self::assertSame(['R'], $other->rarities);
    }

    public function testEntryRejectsAQuantityBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CollectionEntry($this->owner, $this->alpha, new \DateTimeImmutable(), 0);
    }

    public function testTheDatabaseRejectsAQuantityBelowOne(): void
    {
        $this->collection->add($this->owner, $this->alpha);

        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->connection()->executeStatement('UPDATE user_tcg_card SET quantity = 0 WHERE user_id = :user', [
            'user' => $this->owner->getId(),
        ]);
    }

    /**
     * Owner: Alpha x2, Beta x1, Gamma x1. Other user: nothing.
     */
    private function fillCollection(): void
    {
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->alpha);
        $this->collection->add($this->owner, $this->beta);
        $this->collection->add($this->owner, $this->gamma);
        $this->em->clear();
        $owner = $this->em->getRepository(User::class)->findOneBy([
            'email' => self::OWNER_EMAIL,
        ]);
        \assert($owner instanceof User);
        $this->owner = $owner;
    }

    /**
     * @return list<CollectionEntry>
     */
    private function search(CollectionFilter $filter): array
    {
        return $this->collection->findPage($this->owner, $filter, 1, 50)->entries;
    }

    /**
     * @param list<CollectionEntry> $entries
     * @return list<string>
     */
    private function names(array $entries): array
    {
        return array_map(static fn (CollectionEntry $entry): string => (string) $entry->getCard()->getName(), $entries);
    }

    private function quantity(User $user, TcgCard $card): ?int
    {
        $quantity = $this->connection()->fetchOne(
            'SELECT quantity FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card',
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        );

        return $quantity === false ? null : Sql::int($quantity);
    }

    private function rowCount(User $user): int
    {
        return Sql::int($this->connection()->fetchOne('SELECT COUNT(*) FROM user_tcg_card WHERE user_id = :user', [
            'user' => $user->getId(),
        ]));
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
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

    private function createGame(string $name): TcgGame
    {
        $game = new TcgGame()->setName($name)->setLanguage('en')->setLogo('logo.png');
        $this->em->persist($game);

        return $game;
    }

    private function createSet(TcgGame $game, string $name, string $code): TcgSet
    {
        $set = new TcgSet()->setName($name)->setCode($code);
        $game->addSet($set);
        $this->em->persist($set);

        return $set;
    }

    private function createCard(string $name, string $number, string $rarity, TcgSet ...$sets): TcgCard
    {
        $card = new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity($rarity))
            ->setImage('https://example.com/card.jpg');
        $this->em->persist($card);
        foreach ($sets as $set) {
            $set->addCard($card);
        }

        return $card;
    }

    private function deleteFixtures(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'coll-repo-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'COLL-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE name LIKE \'Coll Set %\'');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name LIKE \'Coll Game %\'');
        $this->em->clear();
    }
}
