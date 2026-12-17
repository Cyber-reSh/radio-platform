<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Mediadaten: Logo und Farbe je Sender, Freigabelinks für Werbekunden. */
final class Version20261217000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mediadaten: Senderlogo, Senderfarbe und Freigabelinks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE report_shares (id UUID NOT NULL, revoked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, period VARCHAR(7) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, created_by VARCHAR(180) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, label VARCHAR(200) DEFAULT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B9ACA4E3B3BC57DA ON report_shares (token_hash)');
        $this->addSql('CREATE INDEX report_shares_station_idx ON report_shares (station_id, period)');
        $this->addSql('CREATE INDEX IDX_B9ACA4E321BDB235 ON report_shares (station_id)');
        $this->addSql('CREATE TABLE station_brandings (id UUID NOT NULL, logo BYTEA DEFAULT NULL, logo_type VARCHAR(20) DEFAULT NULL, brand_color VARCHAR(7) DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6C373EC921BDB235 ON station_brandings (station_id)');
        $this->addSql('ALTER TABLE report_shares ADD CONSTRAINT FK_B9ACA4E321BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE station_brandings ADD CONSTRAINT FK_6C373EC921BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report_shares DROP CONSTRAINT FK_B9ACA4E321BDB235');
        $this->addSql('ALTER TABLE station_brandings DROP CONSTRAINT FK_6C373EC921BDB235');
        $this->addSql('DROP TABLE report_shares');
        $this->addSql('DROP TABLE station_brandings');
    }
}
