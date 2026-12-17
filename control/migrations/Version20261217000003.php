<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sendeplan: Sendungen, regelmäßige Sendezeiten und einzelne Ausnahmen.
 */
final class Version20261217000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sendeplan: Sendungen, Sendezeiten und Ausnahmen';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE show_exceptions (id UUID NOT NULL, cancelled_date DATE DEFAULT NULL, starts_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, ends_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, note VARCHAR(200) DEFAULT NULL, show_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_26991FC9D0C1FC64 ON show_exceptions (show_id)');
        $this->addSql('CREATE TABLE show_slots (id UUID NOT NULL, weekday SMALLINT NOT NULL, starts_at VARCHAR(5) NOT NULL, ends_at VARCHAR(5) NOT NULL, valid_from DATE DEFAULT NULL, valid_until DATE DEFAULT NULL, show_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_CAC5510CD0C1FC64 ON show_slots (show_id)');
        $this->addSql('CREATE TABLE shows (id UUID NOT NULL, name VARCHAR(120) NOT NULL, description TEXT DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX shows_station_idx ON shows (station_id)');
        $this->addSql('ALTER TABLE show_exceptions ADD CONSTRAINT FK_26991FC9D0C1FC64 FOREIGN KEY (show_id) REFERENCES shows (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE show_slots ADD CONSTRAINT FK_CAC5510CD0C1FC64 FOREIGN KEY (show_id) REFERENCES shows (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE shows ADD CONSTRAINT FK_6C3BF14421BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE show_exceptions DROP CONSTRAINT FK_26991FC9D0C1FC64');
        $this->addSql('ALTER TABLE show_slots DROP CONSTRAINT FK_CAC5510CD0C1FC64');
        $this->addSql('ALTER TABLE shows DROP CONSTRAINT FK_6C3BF14421BDB235');
        $this->addSql('DROP TABLE show_exceptions');
        $this->addSql('DROP TABLE show_slots');
        $this->addSql('DROP TABLE shows');
    }
}
