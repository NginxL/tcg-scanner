<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260315103458 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add set_code and language columns to tcg_card (required by TcgCardFactory AI scan mapping)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tcg_card ADD set_code VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE tcg_card ADD language VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tcg_card DROP set_code');
        $this->addSql('ALTER TABLE tcg_card DROP language');
    }
}
