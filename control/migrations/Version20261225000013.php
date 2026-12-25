<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Videokanal je Sender: Hash des Streamschlüssels, Leiter der Qualitäten, Zustand der Zuspielung. */
final class Version20261225000013 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Videokanal je Sender für die Annahme per RTMP und SRT';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE video_channels (id UUID NOT NULL, key_hash VARCHAR(64) DEFAULT NULL, enabled BOOLEAN DEFAULT false NOT NULL, ladder JSONB DEFAULT NULL, connected_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, connected_protocol VARCHAR(10) DEFAULT NULL, last_rejected_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_rejected_code VARCHAR(40) DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX video_channels_key_hash_idx ON video_channels (key_hash)');
        $this->addSql('CREATE UNIQUE INDEX video_channels_station_key ON video_channels (station_id)');
        $this->addSql('ALTER TABLE video_channels ADD CONSTRAINT FK_5B96D00A21BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE video_channels');
    }
}
