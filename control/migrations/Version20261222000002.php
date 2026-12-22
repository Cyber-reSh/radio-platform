<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Eigene Domains: Besitznachweis per TXT-Eintrag mit zufälligem Wert je Eintragung (Issue 68). */
final class Version20261222000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigene Domains: Besitznachweis per TXT-Eintrag';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE custom_hosts ADD verification_token VARCHAR(64) DEFAULT '' NOT NULL");
        $this->addSql('ALTER TABLE custom_hosts ADD ownership_ok BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE custom_hosts ADD ownership_message VARCHAR(500) DEFAULT NULL');
        // Jede bestehende Domain bekommt ihren eigenen Wert. Domains, die schon auf die Plattform zeigen, gelten als
        // belegt, damit keine laufende Adresse ausfällt; alle anderen brauchen den TXT-Eintrag.
        $this->addSql("UPDATE custom_hosts SET verification_token = md5(random()::text || id::text) || md5(random()::text || host)");
        $this->addSql("UPDATE custom_hosts SET ownership_ok = true, ownership_message = 'Die Domain war schon vor dem Besitznachweis eingetragen und zeigte auf die Plattform.' WHERE dns_ok = true");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts DROP verification_token');
        $this->addSql('ALTER TABLE custom_hosts DROP ownership_ok');
        $this->addSql('ALTER TABLE custom_hosts DROP ownership_message');
    }
}
