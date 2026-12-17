<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fassungen abgeschlossener Monate mit Regelstand und eingefrorenen Kennzahlen.
 */
final class Version20261217000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistik: Fassungen abgeschlossener Monate';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stats_report_versions (id UUID NOT NULL, superseded_by UUID DEFAULT NULL, period VARCHAR(7) NOT NULL, version INT NOT NULL, rules JSONB NOT NULL, figures JSONB NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, created_by VARCHAR(180) DEFAULT NULL, reason VARCHAR(500) DEFAULT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX stats_report_versions_unique ON stats_report_versions (station_id, period, version)');
        $this->addSql('CREATE INDEX IDX_52A4340721BDB235 ON stats_report_versions (station_id)');
        $this->addSql('ALTER TABLE stats_report_versions ADD CONSTRAINT FK_52A4340721BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_report_versions DROP CONSTRAINT FK_52A4340721BDB235');
        $this->addSql('DROP TABLE stats_report_versions');
    }
}
