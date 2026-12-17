<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stunden, deren verdichtete Werte neu zu rechnen sind. Die Sitzungsbildung trägt sie ein, die Verdichtung arbeitet sie
 * ab. So rechnet jede Stunde nur ein Worker, auch wenn viele Lieferungen dieselbe Stunde berühren.
 */
final class Version20261217000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistik: Warteliste der Stunden für die Verdichtung';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stats_dirty_hours (station_id UUID NOT NULL, hour TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (station_id, hour))');
        $this->addSql('ALTER TABLE stats_dirty_hours ADD CONSTRAINT stats_dirty_hours_station_fk FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE');
        // Die Verdichtung sucht Sitzungen, die eine Stunde berühren; lange Sitzungen findet sie über das Ende.
        $this->addSql('CREATE INDEX stats_sessions_ended_idx ON stats_sessions (station_id, ended_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX stats_sessions_ended_idx');
        $this->addSql('DROP TABLE stats_dirty_hours');
    }
}
