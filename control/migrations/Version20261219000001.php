<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Player zum Einbetten je Sender. */
final class Version20261219000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Player je Sender (player_widgets)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE player_widgets (id UUID NOT NULL, enabled BOOLEAN NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, name VARCHAR(80) NOT NULL, src VARCHAR(40) NOT NULL, options JSONB NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_FCAC1B8421BDB235 ON player_widgets (station_id)');
        $this->addSql('CREATE UNIQUE INDEX player_widgets_station_src_key ON player_widgets (station_id, src)');
        $this->addSql('ALTER TABLE player_widgets ADD CONSTRAINT FK_FCAC1B8421BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE player_widgets');
    }
}
