<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Alarme aufs Handy: Kanäle je Sender neben der E-Mail (Issue 174). */
final class Version20261225000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Alarme: Kanäle für ntfy, Telegram und Webhook';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE alert_channels (id UUID NOT NULL, station_id UUID NOT NULL, type VARCHAR(10) NOT NULL, label VARCHAR(120) DEFAULT NULL, config_encrypted TEXT NOT NULL, enabled BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_delivered_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_failed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_error VARCHAR(500) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX alert_channels_station_idx ON alert_channels (station_id)');
        $this->addSql('ALTER TABLE alert_channels ADD CONSTRAINT FK_86E0128D21BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE alert_channels');
    }
}
