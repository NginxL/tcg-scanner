<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\Tests\Support\Sql;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Takes user_tcg_card back to its shape before the quantity (down), fills it like an installation that has not
 * migrated yet, with and without the leftover unique index of a deleted migration, and runs the migration (up).
 */
#[CoversNothing]
final class CollectionQuantityMigrationTest extends KernelTestCase
{
    private const string MIGRATION = 'DoctrineMigrations\\Version20261202090000';

    private EntityManagerInterface $em;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $this->connection = $em->getConnection();
        $this->deleteFixtures();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Leave the schema migrated whatever happened in the test
        $this->connection->executeStatement('DROP INDEX IF EXISTS uniq_user_tcg_card');
        if (! $this->hasColumn('quantity')) {
            $this->migrate('up');
        }
        $this->deleteFixtures();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function leftoverProvider(): iterable
    {
        yield 'without the leftover index' => ['none'];
        yield 'with the leftover unique index' => ['index'];
        yield 'with the leftover unique constraint' => ['constraint'];
    }

    #[DataProvider('leftoverProvider')]
    public function testExistingRowsSurviveWithQuantityOne(string $leftover): void
    {
        $this->migrate('down');
        self::assertFalse($this->hasColumn('quantity'), 'the schema is back to the shape before the migration');
        self::assertFalse($this->hasColumn('added_at'));
        if ($leftover === 'index') {
            $this->connection->executeStatement('CREATE UNIQUE INDEX uniq_user_tcg_card ON user_tcg_card (user_id, tcg_card_id)');
        } elseif ($leftover === 'constraint') {
            $this->connection->executeStatement('ALTER TABLE user_tcg_card ADD CONSTRAINT uniq_user_tcg_card UNIQUE (user_id, tcg_card_id)');
        }

        [$first, $second] = [$this->createUser('coll-mig-1@example.com'), $this->createUser('coll-mig-2@example.com')];
        [$cardA, $cardB] = [$this->createCard('COLL-M-001'), $this->createCard('COLL-M-002')];
        foreach ([[$first, $cardA], [$first, $cardB], [$second, $cardA]] as [$user, $card]) {
            $this->connection->executeStatement('INSERT INTO user_tcg_card (user_id, tcg_card_id) VALUES (:user, :card)', [
                'user' => $user,
                'card' => $card,
            ]);
        }
        $keys = 'SELECT user_id, tcg_card_id FROM user_tcg_card ORDER BY user_id, tcg_card_id';
        $before = $this->connection->fetchAllNumeric($keys);
        self::assertCount(3, $before);

        $this->migrate('up');

        self::assertSame($before, $this->connection->fetchAllNumeric($keys), 'no row is lost or changed');
        self::assertSame([1, 1, 1], $this->connection->fetchFirstColumn('SELECT quantity FROM user_tcg_card ORDER BY user_id, tcg_card_id'), 'existing rows are one copy');
        // added_at is the time of the migration in UTC (a server in another time zone would be hours off)
        self::assertSame(3, Sql::int($this->connection->fetchOne(
            "SELECT COUNT(*) FROM user_tcg_card WHERE added_at BETWEEN (NOW() AT TIME ZONE 'UTC') - INTERVAL '5 minutes' AND (NOW() AT TIME ZONE 'UTC') + INTERVAL '1 minute'",
        )));

        self::assertSame(0, Sql::int($this->connection->fetchOne("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uniq_user_tcg_card'")), 'the leftover index is gone');
        self::assertSame([], $this->schemaDifferences(), 'doctrine:schema:validate is in sync');
    }

    public function testDownAndUpAreRepeatable(): void
    {
        $this->migrate('down');
        $this->migrate('up');
        $this->migrate('down');
        $this->migrate('up');

        self::assertSame([], $this->schemaDifferences());
    }

    public function testQuantityBelowOneIsRejectedAfterTheMigration(): void
    {
        $user = $this->createUser('coll-mig-1@example.com');
        $card = $this->createCard('COLL-M-001');

        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->connection->executeStatement("INSERT INTO user_tcg_card (user_id, tcg_card_id, quantity, added_at) VALUES (:user, :card, 0, '2026-01-01 00:00:00')", [
            'user' => $user,
            'card' => $card,
        ]);
    }

    private function migrate(string $direction): void
    {
        // Migrations are deliberately not autoloaded
        require_once \dirname(__DIR__, 3) . '/migrations/Version20261202090000.php';
        $migration = $this->instantiate(self::MIGRATION);
        if ($direction === 'up') {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    private function instantiate(string $class): AbstractMigration
    {
        self::assertTrue(class_exists($class));
        $migration = new \ReflectionClass($class)->newInstance($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }

    private function hasColumn(string $column): bool
    {
        return Sql::int($this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'user_tcg_card' AND column_name = :column",
            [
                'column' => $column,
            ],
        )) === 1;
    }

    /**
     * What doctrine:schema:update would still change; empty when the schema is in sync with the mapping.
     *
     * @return list<string>
     */
    private function schemaDifferences(): array
    {
        $statements = new SchemaTool($this->em)->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());

        // The console command ignores the table of the migrations library, so does this check
        return array_values(array_filter(
            $statements,
            static fn (string $sql): bool => $sql !== 'DROP TABLE doctrine_migration_versions',
        ));
    }

    private function createUser(string $email): int
    {
        $user = new User();
        $user->setEmail(new Email($email));
        $user->setPassword('x');
        $user->setIsVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return (int) $user->getId();
    }

    private function createCard(string $number): int
    {
        $card = new TcgCard()
            ->setName('Sample Card ' . $number)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity('C'))
            ->setImage('https://example.com/card.jpg');
        $this->em->persist($card);
        $this->em->flush();

        return (int) $card->getId();
    }

    private function deleteFixtures(): void
    {
        $this->connection->executeStatement('DELETE FROM "user" WHERE email LIKE \'coll-mig-%\'');
        $this->connection->executeStatement('DELETE FROM tcg_card WHERE card_number LIKE \'COLL-M-%\'');
        $this->em->clear();
    }
}
