<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\CoversNothing;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the SQL of the migration against rows that only differ in case: unique rows are lower-cased, rows whose
 * lower-cased address would collide with another row stay as they are, and nothing fails.
 */
#[CoversNothing]
final class LowerCaseEmailMigrationTest extends KernelTestCase
{
    private const array EMAILS = [
        'Mig-Single@Example.com',
        'mig-already@example.com',
        'Mig-Clash@Example.com',
        'mig-clash@example.com',
        'MIG-CLASH-2@example.com',
        'Mig-Clash-2@example.com',
    ];

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->deleteRows();
        foreach (self::EMAILS as $email) {
            $this->connection->executeStatement(
                'INSERT INTO "user" (email, roles, password, is_verified) VALUES (:email, :roles, :password, true)',
                [
                    'email' => $email,
                    'roles' => '[]',
                    'password' => 'x',
                ],
            );
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteRows();
        parent::tearDown();
    }

    public function testLowerCasesOnlyRowsWithoutACollision(): void
    {
        // Migrations are deliberately not autoloaded
        require_once \dirname(__DIR__, 3) . '/migrations/Version20261201120000.php';
        $migration = $this->instantiate('DoctrineMigrations\\Version20261201120000');
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }

        $emails = $this->connection->fetchFirstColumn('SELECT email FROM "user" WHERE LOWER(email) LIKE \'mig-%\' ORDER BY email');
        sort($emails);
        $expected = self::EMAILS;
        $expected[0] = 'mig-single@example.com';
        sort($expected);
        self::assertSame($expected, $emails);
    }

    private function instantiate(string $class): AbstractMigration
    {
        self::assertTrue(class_exists($class));
        $migration = new \ReflectionClass($class)->newInstance($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }

    private function deleteRows(): void
    {
        $this->connection->executeStatement('DELETE FROM "user" WHERE LOWER(email) LIKE \'mig-%\'');
    }
}
