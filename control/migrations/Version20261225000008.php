<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Monatlicher Versand der Mediadaten: Versandtag, Empfänger und verschickte Mails (Issue 181). */
final class Version20261225000008 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mediadaten monatlich per Mail';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE report_mail_plans (id UUID NOT NULL, active_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, send_day SMALLINT NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_12E6168521BDB235 ON report_mail_plans (station_id)');
        $this->addSql('CREATE TABLE report_recipients (id UUID NOT NULL, token VARCHAR(64) NOT NULL, unsubscribed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, email VARCHAR(180) NOT NULL, created_by VARCHAR(180) NOT NULL, subscribed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7241EFF5F37A13B ON report_recipients (token)');
        $this->addSql('CREATE UNIQUE INDEX report_recipients_unique ON report_recipients (station_id, email)');
        $this->addSql('CREATE INDEX IDX_7241EFF21BDB235 ON report_recipients (station_id)');
        $this->addSql('CREATE TABLE report_mails (id UUID NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, failures SMALLINT NOT NULL, period VARCHAR(7) NOT NULL, next_attempt_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, recipient_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX report_mails_unique ON report_mails (recipient_id, period)');
        $this->addSql('CREATE INDEX IDX_4944277CE92F8F78 ON report_mails (recipient_id)');
        $this->addSql('ALTER TABLE report_mail_plans ADD CONSTRAINT FK_12E6168521BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE report_recipients ADD CONSTRAINT FK_7241EFF21BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE report_mails ADD CONSTRAINT FK_4944277CE92F8F78 FOREIGN KEY (recipient_id) REFERENCES report_recipients (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE report_shares ADD by_mail BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report_shares DROP by_mail');
        $this->addSql('DROP TABLE report_mails');
        $this->addSql('DROP TABLE report_recipients');
        $this->addSql('DROP TABLE report_mail_plans');
    }
}
