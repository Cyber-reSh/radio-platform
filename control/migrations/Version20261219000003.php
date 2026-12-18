<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Eigene Domains: Weg zum Zertifikat (HTTP oder DNS-Alias) mit eigener Prüfung. */
final class Version20261219000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigene Domains: TLS über HTTP oder DNS-Alias';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE custom_hosts ADD tls_method VARCHAR(10) DEFAULT 'http' NOT NULL");
        $this->addSql('ALTER TABLE custom_hosts ADD tls_ok BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE custom_hosts ADD tls_message VARCHAR(500) DEFAULT NULL');
        // Bestehende Domains holen ihr Zertifikat schon über HTTP: Sie bleiben ohne Unterbrechung in Traefik.
        $this->addSql("UPDATE custom_hosts SET tls_ok = dns_ok, tls_message = CASE WHEN dns_ok THEN 'Das Zertifikat kommt über HTTP. Port 80 der Plattform muss dafür von außen erreichbar sein.' ELSE NULL END");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_hosts DROP tls_method');
        $this->addSql('ALTER TABLE custom_hosts DROP tls_ok');
        $this->addSql('ALTER TABLE custom_hosts DROP tls_message');
    }
}
