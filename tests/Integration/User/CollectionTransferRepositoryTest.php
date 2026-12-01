<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\At;
use App\Tests\Support\Sql;
use App\User\Collection\CollectionExportRow;
use App\User\Collection\CollectionImportCounts;
use App\User\Collection\CollectionImportEntry;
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
#[UsesClass(CollectionExportRow::class)]
#[UsesClass(CollectionImportCounts::class)]
#[UsesClass(CollectionImportEntry::class)]
#[UsesClass(User::class)]
final class CollectionTransferRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private CollectionEntryRepositoryInterface $collection;

    private User $owner;

    private User $other;

    /**
     * @var list<TcgCard>
     */
    private array $cards = [];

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

        $this->owner = $this->createUser('xfer-owner@example.com');
        $this->other = $this->createUser('xfer-other@example.com');
        $game = new TcgGame()->setName('Xfer Game')->setLanguage('en')->setLogo('logo.png');
        $setOne = new TcgSet()->setName('Xfer Set One')->setCode('XS1');
        $setTwo = new TcgSet()->setName('Xfer Set Two')->setCode('XS2');
        $game->addSet($setOne);
        $game->addSet($setTwo);
        $this->em->persist($game);
        $this->em->persist($setOne);
        $this->em->persist($setTwo);
        foreach ([1, 2, 3, 4, 5] as $number) {
            $card = new TcgCard()
                ->setName('Sample Card ' . $number)
                ->setCardNumber(new CardNumber('XFER-00' . $number))
                ->setRarity(new Rarity('C'))
                ->setImage('https://example.com/card.jpg');
            $this->em->persist($card);
            $setOne->addCard($card);
            $this->cards[] = $card;
        }
        $setTwo->addCard($this->card(0)); // card 1 is in two sets
        $this->em->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteFixtures();
        parent::tearDown();
    }

    public function testSetQuantitiesCreatesMissingEntriesAndSetsExistingOnes(): void
    {
        $this->collection->add($this->owner, $this->card(0));
        $this->collection->add($this->owner, $this->card(0));
        $this->collection->add($this->owner, $this->card(1));

        $counts = $this->collection->setQuantities($this->owner, [
            new CollectionImportEntry($this->id(0), 7, null), // set, was 2
            new CollectionImportEntry($this->id(1), 1, null), // already 1
            new CollectionImportEntry($this->id(2), 3, null), // new
        ]);

        self::assertSame([1, 1, 1], [$counts->created, $counts->updated, $counts->unchanged]);
        self::assertSame([7, 1, 3, null, null], $this->quantities($this->owner));
    }

    public function testCardsThatAreNotInTheListStayUntouched(): void
    {
        $this->collection->add($this->owner, $this->card(3));

        $this->collection->setQuantities($this->owner, [new CollectionImportEntry($this->id(0), 2, null)]);

        self::assertSame([2, null, null, 1, null], $this->quantities($this->owner));
    }

    public function testRunningTheSameImportTwiceChangesNothing(): void
    {
        $entries = [new CollectionImportEntry($this->id(0), 4, null), new CollectionImportEntry($this->id(1), 2, null)];
        $this->collection->setQuantities($this->owner, $entries);
        $before = $this->connection()->fetchAllAssociative('SELECT * FROM user_tcg_card WHERE user_id = :user ORDER BY tcg_card_id', [
            'user' => $this->owner->getId(),
        ]);

        $counts = $this->collection->setQuantities($this->owner, $entries);

        self::assertSame([0, 0, 2], [$counts->created, $counts->updated, $counts->unchanged]);
        self::assertSame($before, $this->connection()->fetchAllAssociative('SELECT * FROM user_tcg_card WHERE user_id = :user ORDER BY tcg_card_id', [
            'user' => $this->owner->getId(),
        ]));
    }

    public function testAnExistingEntryKeepsItsDateAndANewOneTakesTheGivenOneOrNow(): void
    {
        $this->collection->add($this->owner, $this->card(0));
        $old = $this->addedAt($this->owner, 0);
        $given = new \DateTimeImmutable('2020-01-02 03:04:05', new \DateTimeZone('UTC'));

        $this->collection->setQuantities($this->owner, [
            new CollectionImportEntry($this->id(0), 9, $given),
            new CollectionImportEntry($this->id(1), 1, $given),
            new CollectionImportEntry($this->id(2), 1, null),
        ]);

        self::assertSame($old, $this->addedAt($this->owner, 0), 'an existing entry keeps its date');
        self::assertSame('2020-01-02 03:04:05', $this->addedAt($this->owner, 1));
        $now = new \DateTimeImmutable($this->addedAt($this->owner, 2), new \DateTimeZone('UTC'));
        self::assertLessThan(60, abs($now->getTimestamp() - new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->getTimestamp()));
    }

    public function testSetQuantitiesOnlyEverWritesToTheGivenUser(): void
    {
        $this->collection->add($this->other, $this->card(0));

        $this->collection->setQuantities($this->owner, [new CollectionImportEntry($this->id(0), 5, null)]);

        self::assertSame([1, null, null, null, null], $this->quantities($this->other), 'the other user keeps their quantity');
        self::assertSame([5, null, null, null, null], $this->quantities($this->owner));
    }

    public function testSetQuantitiesIsOneTransaction(): void
    {
        try {
            $this->collection->setQuantities($this->owner, [
                new CollectionImportEntry($this->id(0), 2, null),
                new CollectionImportEntry(2_000_000_000, 1, null), // no such card: foreign key violation
            ]);
            self::fail('the unknown card id must fail');
        } catch (\Throwable) {
            self::assertSame([null, null, null, null, null], $this->quantities($this->owner), 'the first entry was rolled back');
        }
    }

    public function testFindCardIdsByFindIdsIgnoresUnknownKeys(): void
    {
        $ids = $this->collection->findCardIdsByFindIds(['XFER-001 C', 'XFER-003 C', 'XFER-001 C', 'NOPE-1 C', '']);

        self::assertSame([
            'XFER-001 C' => $this->id(0),
            'XFER-003 C' => $this->id(2),
        ], $ids);
        self::assertSame([], $this->collection->findCardIdsByFindIds([]));
    }

    public function testExportChunksListTheUsersEntriesInChunks(): void
    {
        foreach ([4, 0, 2, 1, 3] as $index) {
            $this->collection->add($this->owner, $this->card($index));
        }
        $this->collection->add($this->owner, $this->card(2));
        $this->collection->add($this->other, $this->card(0));

        $chunks = iterator_to_array($this->collection->exportChunks($this->owner, 2), false);

        self::assertSame([2, 2, 1], array_map(\count(...), $chunks));
        $rows = array_merge(...$chunks);
        self::assertSame(
            ['XFER-001 C', 'XFER-002 C', 'XFER-003 C', 'XFER-004 C', 'XFER-005 C'],
            array_map(static fn (CollectionExportRow $row): string => $row->findId, $rows),
        );
        self::assertSame(2, At::of($rows, 2)->quantity);
        self::assertSame('Sample Card 1', At::of($rows, 0)->name);
        self::assertSame('XFER-001', At::of($rows, 0)->cardNumber);
        self::assertSame('C', At::of($rows, 0)->rarity);
        self::assertSame('Xfer Game', At::of($rows, 0)->game);
        self::assertSame('Xfer Set One', At::of($rows, 0)->set, 'a card in two sets appears once, with the set that has the lowest id');
        self::assertSame('UTC', At::of($rows, 0)->addedAt->getTimezone()->getName());
    }

    public function testExportChunksOfAnEmptyCollectionAreEmptyAndExactMultiplesDoNotAddAnEmptyChunk(): void
    {
        self::assertSame([], iterator_to_array($this->collection->exportChunks($this->owner), false));

        $this->collection->add($this->owner, $this->card(0));
        $this->collection->add($this->owner, $this->card(1));
        $chunks = iterator_to_array($this->collection->exportChunks($this->owner, 2), false);
        self::assertSame([2], array_map(\count(...), $chunks));
    }

    private function card(int $index): TcgCard
    {
        return At::of($this->cards, $index);
    }

    private function id(int $index): int
    {
        return $this->card($index)->getId() ?? throw new \LogicException('The fixture card is not persisted.');
    }

    /**
     * @return list<int|null> the quantity of each fixture card, null if the user does not own it
     */
    private function quantities(User $user): array
    {
        $quantities = [];
        foreach (array_keys($this->cards) as $index) {
            $quantity = $this->connection()->fetchOne('SELECT quantity FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card', [
                'user' => $user->getId(),
                'card' => $this->id($index),
            ]);
            $quantities[] = $quantity === false ? null : Sql::int($quantity);
        }

        return $quantities;
    }

    private function addedAt(User $user, int $index): string
    {
        $value = $this->connection()->fetchOne('SELECT added_at FROM user_tcg_card WHERE user_id = :user AND tcg_card_id = :card', [
            'user' => $user->getId(),
            'card' => $this->id($index),
        ]);
        \assert(\is_string($value));

        return $value;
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

    private function deleteFixtures(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'xfer-%\'');
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'XFER-%\'');
        $connection->executeStatement('DELETE FROM tcg_set WHERE code IN (\'XS1\', \'XS2\')');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = \'Xfer Game\'');
        $this->em->clear();
    }
}
