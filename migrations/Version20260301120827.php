<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260301120827 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE tcg_card_price_log ADD price_currency VARCHAR(64) NOT NULL');
        $this->addSql('ALTER TABLE tcg_card_price_log RENAME COLUMN price TO price_amount');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE tcg_card_price_log DROP price_currency');
        $this->addSql('ALTER TABLE tcg_card_price_log RENAME COLUMN price_amount TO price');
    }
}
