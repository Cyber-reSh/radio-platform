<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Ankunft der Hörerdaten: letzter Empfang je Knoten, gescheiterte Lieferungen und verschickte Mails. */
final class Version20261224000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hörerdaten: letzter Empfang je Knoten, gescheiterte Lieferungen, Alarme';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ingest_nodes (name VARCHAR(64) NOT NULL, last_received_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (name))');
        $this->addSql('INSERT INTO ingest_nodes (name, last_received_at) SELECT node, MAX(created_at) FROM stats_connections GROUP BY node');
        $this->addSql('ALTER TABLE ingest_batches ADD failed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE TABLE ingest_alerts (id UUID NOT NULL, kind VARCHAR(20) NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, recipients JSONB NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX ingest_alerts_sent_idx ON ingest_alerts (sent_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ingest_alerts');
        $this->addSql('ALTER TABLE ingest_batches DROP failed_at');
        $this->addSql('DROP TABLE ingest_nodes');
    }
}
