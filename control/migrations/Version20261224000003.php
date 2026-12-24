<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Zahl der Prüfungen in Folge, bei denen der DNS-Eintrag einer eigenen Domain fehlte. */
final class Version20261224000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigene Domains: fehlende DNS-Einträge zählen';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts ADD dns_misses INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts DROP dns_misses');
    }
}
