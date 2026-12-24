<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Reservequelle, die bei einem Ausfall der Zuspielung übernimmt (Issue 176). */
final class Version20261225000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sender: Reservequelle';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE stations ADD reserve_mode VARCHAR(10) DEFAULT 'off' NOT NULL");
        $this->addSql('ALTER TABLE stations ADD reserve_pull_url VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE stations ADD reserve_password_encrypted TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations DROP reserve_password_encrypted');
        $this->addSql('ALTER TABLE stations DROP reserve_pull_url');
        $this->addSql('ALTER TABLE stations DROP reserve_mode');
    }
}
