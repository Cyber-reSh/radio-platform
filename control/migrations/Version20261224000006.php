<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Anmeldung ohne Passwort: Passkeys der Konten und einmalige Anmeldelinks vom Server. */
final class Version20261224000006 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Konten: Passkeys und einmalige Anmeldelinks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE passkeys (id UUID NOT NULL, user_id UUID NOT NULL, credential_id VARCHAR(1400) NOT NULL, record JSONB NOT NULL, name VARCHAR(60) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_used_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX passkeys_credential_key ON passkeys (credential_id)');
        $this->addSql('CREATE INDEX passkeys_user_idx ON passkeys (user_id)');
        $this->addSql('ALTER TABLE passkeys ADD CONSTRAINT FK_42BD7728A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE login_links (id UUID NOT NULL, user_id UUID NOT NULL, token_hash VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, used_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX login_links_token_key ON login_links (token_hash)');
        $this->addSql('CREATE INDEX login_links_user_idx ON login_links (user_id)');
        $this->addSql('ALTER TABLE login_links ADD CONSTRAINT FK_D7F2668CA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE login_links');
        $this->addSql('DROP TABLE passkeys');
    }
}
