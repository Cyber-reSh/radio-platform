<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Klangbearbeitung je Sender, geplantes Umschalten und Hörerverlauf für die Planung';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listener_samples (id UUID NOT NULL, sampled_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, listeners INT NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX listener_samples_station_idx ON listener_samples (station_id, sampled_at)');
        $this->addSql('CREATE INDEX listener_samples_sampled_idx ON listener_samples (sampled_at)');
        $this->addSql('CREATE INDEX IDX_F9E72C3821BDB235 ON listener_samples (station_id)');
        $this->addSql('CREATE TABLE sound_switch_plans (id UUID NOT NULL, status VARCHAR(20) NOT NULL, zero_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, listeners_at_execution INT DEFAULT NULL, outcome VARCHAR(500) DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, target_enabled BOOLEAN NOT NULL, mode VARCHAR(20) NOT NULL, run_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, window_start TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, deadline TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, on_deadline VARCHAR(10) NOT NULL, early_when_empty BOOLEAN NOT NULL, created_by VARCHAR(180) DEFAULT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX sound_switch_plans_status_idx ON sound_switch_plans (status)');
        $this->addSql('CREATE INDEX IDX_ACBBEA7021BDB235 ON sound_switch_plans (station_id)');
        $this->addSql('CREATE TABLE station_sounds (id UUID NOT NULL, on_air JSONB NOT NULL, draft JSONB NOT NULL, on_air_preset VARCHAR(20) NOT NULL, draft_preset VARCHAR(20) NOT NULL, applied_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, applied_by VARCHAR(180) DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_3EC1151721BDB235 ON station_sounds (station_id)');
        $this->addSql('ALTER TABLE listener_samples ADD CONSTRAINT FK_F9E72C3821BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE sound_switch_plans ADD CONSTRAINT FK_ACBBEA7021BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE station_sounds ADD CONSTRAINT FK_3EC1151721BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE stations ADD sound_enabled BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listener_samples DROP CONSTRAINT FK_F9E72C3821BDB235');
        $this->addSql('ALTER TABLE sound_switch_plans DROP CONSTRAINT FK_ACBBEA7021BDB235');
        $this->addSql('ALTER TABLE station_sounds DROP CONSTRAINT FK_3EC1151721BDB235');
        $this->addSql('DROP TABLE listener_samples');
        $this->addSql('DROP TABLE sound_switch_plans');
        $this->addSql('DROP TABLE station_sounds');
        $this->addSql('ALTER TABLE stations DROP sound_enabled');
    }
}
