<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Zwischenspeicher der Cover-Suche. */
final class Version20261219000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cover je Titel (cover_art)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cover_art (lookup_key VARCHAR(40) NOT NULL, url VARCHAR(1000) DEFAULT NULL, source VARCHAR(20) NOT NULL, looked_up_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (lookup_key))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cover_art');
    }
}
