<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Mitschnitt des Programms: Einstellung je Sender und verschickte Alarme (Issue 178). */
final class Version20261225000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mitschnitt: Einstellung je Sender und verschickte Alarme';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations ADD recording_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE stations ADD recording_stream VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE stations ADD recording_days INT DEFAULT NULL');
        $this->addSql('CREATE TABLE recording_alerts (id UUID NOT NULL, kind VARCHAR(20) NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, recipients JSONB NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX recording_alerts_sent_idx ON recording_alerts (sent_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recording_alerts');
        $this->addSql('ALTER TABLE stations DROP recording_enabled');
        $this->addSql('ALTER TABLE stations DROP recording_stream');
        $this->addSql('ALTER TABLE stations DROP recording_days');
    }
}
