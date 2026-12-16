<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigene Domains: Ergebnis der DNS-Prüfung als Text für die Oberfläche';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts ADD dns_message VARCHAR(500) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts DROP dns_message');
    }
}
