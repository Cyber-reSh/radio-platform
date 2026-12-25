<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Öffentlicher Sendeplan, je Sender einschaltbar (Issue 180). */
final class Version20261225000007 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Öffentlicher Sendeplan je Sender';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations ADD schedule_public BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations DROP schedule_public');
    }
}
