<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Länge des IPv6-Netzes, das in den Hörer-Schlüssel eines Monats eingeht. Bestehende Monate behalten null und damit die
 * volle Adresse, damit kein Monat gemischt gezählt wird.
 */
final class Version20261224000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistik: IPv6-Netzlänge je Monat';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_listener_keys ADD ipv6_prefix_bits SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_listener_keys DROP ipv6_prefix_bits');
    }
}
