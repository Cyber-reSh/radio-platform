<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Verschickte Mails über die tägliche Sicherung auf einem anderen Server. */
final class Version20261223000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sicherung auf einem anderen Server: verschickte Mails';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backup_alerts (id UUID NOT NULL, kind VARCHAR(20) NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, recipients JSONB NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backup_alerts_sent_idx ON backup_alerts (sent_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backup_alerts');
    }
}
