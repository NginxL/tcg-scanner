<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lower-case the e-mail addresses of existing users (rows whose lower-cased address would collide are left alone)';
    }

    public function up(Schema $schema): void
    {
        // The unique index is case-sensitive, so two rows may differ only in case; those keep their spelling
        // (the owner has to merge them by hand) instead of failing the migration.
        $this->addSql(<<<'SQL'
            UPDATE "user" AS u
            SET email = LOWER(u.email)
            WHERE u.email <> LOWER(u.email)
              AND NOT EXISTS (
                  SELECT 1 FROM "user" AS o WHERE o.id <> u.id AND LOWER(o.email) = LOWER(u.email)
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Irreversible: the original spelling is not kept. Lower-case addresses stay valid.
    }
}
