<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Nachgetragene Angaben zu gespielten Titeln für die Sendemeldung (Issue 177). */
final class Version20261225000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sendemeldung: nachgetragene Angaben zu Titeln';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE track_details (id UUID NOT NULL, track_key VARCHAR(40) NOT NULL, artist VARCHAR(500) DEFAULT NULL, title VARCHAR(500) DEFAULT NULL, album VARCHAR(500) DEFAULT NULL, label VARCHAR(200) DEFAULT NULL, label_code VARCHAR(20) DEFAULT NULL, isrc VARCHAR(12) DEFAULT NULL, catalogue_number VARCHAR(60) DEFAULT NULL, is_music BOOLEAN DEFAULT true NOT NULL, raw_title TEXT NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_ABB8939721BDB235 ON track_details (station_id)');
        $this->addSql('CREATE UNIQUE INDEX track_details_station_track_key ON track_details (station_id, track_key)');
        $this->addSql('ALTER TABLE track_details ADD CONSTRAINT FK_ABB8939721BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE track_details');
    }
}
