<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hörsitzungen über HLS: Segmentabrufe tragen den Sitzungsschlüssel aus dem Link (als Prüfsumme) und die Qualität,
 * die Sitzung nennt ihre Art (icecast oder hls) und zählt die Segmente je Qualität. stats_hls_variants hält den Namen
 * zu der Kennung, unter der eine Qualität in den Aufteilungen nach Stream steht.
 * Alle neuen Spalten haben eine feste Vorgabe; PostgreSQL schreibt dafür keine bestehende Zeile neu.
 */
final class Version20261225000012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistik für Hörsitzungen über HLS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_connections ADD hls_session CHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE stats_connections ADD hls_variant VARCHAR(40) DEFAULT NULL');
        $this->addSql("ALTER TABLE stats_sessions ADD protocol VARCHAR(16) DEFAULT 'icecast' NOT NULL");
        $this->addSql('ALTER TABLE stats_sessions ADD hls_session CHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE stats_sessions ADD hls_variants JSONB DEFAULT NULL');
        $this->addSql('CREATE INDEX stats_sessions_hls_idx ON stats_sessions (station_id, hls_session, ended_at) WHERE hls_session IS NOT NULL');
        $this->addSql('CREATE TABLE stats_hls_variants (id UUID NOT NULL, variant VARCHAR(40) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX stats_hls_variants_variant_idx ON stats_hls_variants (variant)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE stats_hls_variants');
        $this->addSql('DROP INDEX stats_sessions_hls_idx');
        $this->addSql('ALTER TABLE stats_sessions DROP hls_variants');
        $this->addSql('ALTER TABLE stats_sessions DROP hls_session');
        $this->addSql('ALTER TABLE stats_sessions DROP protocol');
        $this->addSql('ALTER TABLE stats_connections DROP hls_variant');
        $this->addSql('ALTER TABLE stats_connections DROP hls_session');
    }
}
