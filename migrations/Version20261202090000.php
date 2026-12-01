<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The collection becomes an entity with a quantity. The table user_tcg_card keeps its rows: every existing row stays
 * and gets quantity 1 and the time of the migration (UTC) as added_at. Nothing is deleted except the duplicate unique
 * index uniq_user_tcg_card that some installations still carry from a migration that no longer exists (the primary
 * key on the same two columns already enforces it).
 */
final class Version20261202090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add quantity and added_at to user_tcg_card (existing rows get quantity 1) and drop the leftover uniq_user_tcg_card';
    }

    public function up(Schema $schema): void
    {
        // Only some installations have it, as a unique index or as the constraint behind one
        $this->addSql('ALTER TABLE user_tcg_card DROP CONSTRAINT IF EXISTS uniq_user_tcg_card');
        $this->addSql('DROP INDEX IF EXISTS uniq_user_tcg_card');

        // The defaults fill the existing rows and are removed again, so new rows must state both values
        $this->addSql('ALTER TABLE user_tcg_card ADD quantity INT DEFAULT 1 NOT NULL');
        $this->addSql("ALTER TABLE user_tcg_card ADD added_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT (NOW() AT TIME ZONE 'UTC') NOT NULL");
        $this->addSql('ALTER TABLE user_tcg_card ALTER quantity DROP DEFAULT');
        $this->addSql('ALTER TABLE user_tcg_card ALTER added_at DROP DEFAULT');
        $this->addSql('ALTER TABLE user_tcg_card ADD CONSTRAINT chk_user_tcg_card_quantity CHECK (quantity >= 1)');
    }

    /**
     * Loses the quantities (a card owned several times is a single row again) and the added_at times.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_tcg_card DROP CONSTRAINT chk_user_tcg_card_quantity');
        $this->addSql('ALTER TABLE user_tcg_card DROP quantity');
        $this->addSql('ALTER TABLE user_tcg_card DROP added_at');
    }
}
