<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Zuspielung ohne TLS gilt je Sender nur mit ausdrücklicher Erlaubnis (Issue 57). */
final class Version20261222000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sender: Erlaubnis für die Zuspielung ohne TLS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations ADD ingest_plain_allowed BOOLEAN DEFAULT false NOT NULL');
        // Bestehende Sender behalten ihren Zugang ohne TLS: Ihre Sendeprogramme senden sonst nach dem Update nicht mehr.
        $this->addSql('UPDATE stations SET ingest_plain_allowed = true');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations DROP ingest_plain_allowed');
    }
}
