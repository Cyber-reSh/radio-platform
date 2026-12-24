<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Konten: zweiter Faktor, Sperre und Beenden anderer Sitzungen (Issue 175). */
final class Version20261225000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Konten: zweiter Faktor, Sperre, Sitzungsstand';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD locked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE users ADD session_version INT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE second_factors (id UUID NOT NULL, user_id UUID NOT NULL, secret_encrypted TEXT NOT NULL, recovery_codes JSONB NOT NULL, last_used_step BIGINT NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX second_factors_user_key ON second_factors (user_id)');
        $this->addSql('ALTER TABLE second_factors ADD CONSTRAINT FK_SECOND_FACTORS_USER FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE second_factors');
        $this->addSql('ALTER TABLE users DROP session_version');
        $this->addSql('ALTER TABLE users DROP locked_at');
    }
}
