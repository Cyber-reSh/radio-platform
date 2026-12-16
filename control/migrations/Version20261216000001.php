<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Grundschema Phase 1a: Konten, Sender, Streams, Ereignisse, Altadressen, Umzugsliste, Alarme';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE alerts_sent (id UUID NOT NULL, kind VARCHAR(20) NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, recipients JSONB NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX alerts_sent_station_idx ON alerts_sent (station_id, sent_at)');
        $this->addSql('CREATE INDEX IDX_7DD5681421BDB235 ON alerts_sent (station_id)');
        $this->addSql('CREATE TABLE audit_events (id UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, actor_id UUID DEFAULT NULL, action VARCHAR(100) NOT NULL, subject_type VARCHAR(50) NOT NULL, subject_id VARCHAR(100) DEFAULT NULL, data JSONB NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX audit_events_created_idx ON audit_events (created_at)');
        $this->addSql('CREATE INDEX audit_events_subject_idx ON audit_events (subject_type, subject_id)');
        $this->addSql('CREATE TABLE custom_hosts (id UUID NOT NULL, dns_checked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, dns_ok BOOLEAN DEFAULT NULL, host VARCHAR(253) NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX custom_hosts_host_key ON custom_hosts (host)');
        $this->addSql('CREATE INDEX IDX_1BC09ED021BDB235 ON custom_hosts (station_id)');
        $this->addSql('CREATE TABLE host_aliases (id UUID NOT NULL, host VARCHAR(253) DEFAULT NULL, port INT DEFAULT NULL, path VARCHAR(255) NOT NULL, target_kind VARCHAR(10) NOT NULL, status_format VARCHAR(20) DEFAULT NULL, station_id UUID NOT NULL, stream_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX host_aliases_key ON host_aliases (host, port, path) NULLS NOT DISTINCT');
        $this->addSql('CREATE INDEX IDX_68EE970821BDB235 ON host_aliases (station_id)');
        $this->addSql('CREATE INDEX IDX_68EE9708D0ED463E ON host_aliases (stream_id)');
        $this->addSql('CREATE TABLE invitations (id UUID NOT NULL, accepted_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, token_hash VARCHAR(64) NOT NULL, email VARCHAR(180) NOT NULL, role VARCHAR(20) NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, station_id UUID DEFAULT NULL, invited_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX invitations_token_key ON invitations (token_hash)');
        $this->addSql('CREATE INDEX IDX_232710AE21BDB235 ON invitations (station_id)');
        $this->addSql('CREATE INDEX IDX_232710AEA7B4A7E3 ON invitations (invited_by_id)');
        $this->addSql('CREATE TABLE memberships (id UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, role VARCHAR(20) NOT NULL, user_id UUID NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX memberships_user_station_key ON memberships (user_id, station_id)');
        $this->addSql('CREATE INDEX IDX_865A4776A76ED395 ON memberships (user_id)');
        $this->addSql('CREATE INDEX IDX_865A477621BDB235 ON memberships (station_id)');
        $this->addSql('CREATE TABLE migration_items (id UUID NOT NULL, switched BOOLEAN NOT NULL, switched_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, label VARCHAR(120) NOT NULL, url VARCHAR(500) DEFAULT NULL, kind VARCHAR(20) NOT NULL, note TEXT DEFAULT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_6607FD3421BDB235 ON migration_items (station_id)');
        $this->addSql('CREATE TABLE password_resets (id UUID NOT NULL, used_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, token_hash VARCHAR(64) NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX password_resets_token_key ON password_resets (token_hash)');
        $this->addSql('CREATE INDEX IDX_9EDAFEA1A76ED395 ON password_resets (user_id)');
        $this->addSql('CREATE TABLE relay_outputs (id UUID NOT NULL, enabled BOOLEAN NOT NULL, protocol VARCHAR(10) NOT NULL, host VARCHAR(255) NOT NULL, port INT NOT NULL, mount VARCHAR(255) DEFAULT NULL, username VARCHAR(100) DEFAULT NULL, password_encrypted TEXT NOT NULL, label VARCHAR(120) DEFAULT NULL, station_id UUID NOT NULL, template_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_40D91B2221BDB235 ON relay_outputs (station_id)');
        $this->addSql('CREATE INDEX IDX_40D91B225DA0FB8 ON relay_outputs (template_id)');
        $this->addSql('CREATE TABLE settings (value JSON NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_by UUID DEFAULT NULL, setting_key VARCHAR(100) NOT NULL, PRIMARY KEY (setting_key))');
        $this->addSql('CREATE TABLE source_events (id UUID NOT NULL, type VARCHAR(30) NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, data JSONB NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX source_events_station_time_idx ON source_events (station_id, occurred_at)');
        $this->addSql('CREATE INDEX IDX_E57872AC21BDB235 ON source_events (station_id)');
        $this->addSql('CREATE TABLE station_streams (id UUID NOT NULL, enabled BOOLEAN NOT NULL, delivery_mode VARCHAR(10) NOT NULL, station_id UUID NOT NULL, template_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX station_streams_station_template_key ON station_streams (station_id, template_id)');
        $this->addSql('CREATE INDEX IDX_4659DFA421BDB235 ON station_streams (station_id)');
        $this->addSql('CREATE INDEX IDX_4659DFA45DA0FB8 ON station_streams (template_id)');
        $this->addSql('CREATE TABLE stations (id UUID NOT NULL, source_mode VARCHAR(20) NOT NULL, source_protocol VARCHAR(20) NOT NULL, pull_url VARCHAR(500) DEFAULT NULL, source_password_encrypted TEXT NOT NULL, source_codec VARCHAR(10) NOT NULL, source_bitrate INT DEFAULT NULL, alert_emails JSONB NOT NULL, source_format_mismatch BOOLEAN NOT NULL, detected_format VARCHAR(100) DEFAULT NULL, fallback_original_name VARCHAR(255) DEFAULT NULL, fallback_updated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, enabled BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, slug VARCHAR(40) NOT NULL, name VARCHAR(120) NOT NULL, harbor_port INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX stations_slug_key ON stations (slug)');
        $this->addSql('CREATE UNIQUE INDEX stations_harbor_port_key ON stations (harbor_port)');
        $this->addSql('CREATE TABLE stream_templates (id UUID NOT NULL, slug VARCHAR(40) NOT NULL, name VARCHAR(80) NOT NULL, codec VARCHAR(10) NOT NULL, aac_profile VARCHAR(10) DEFAULT NULL, bitrate INT NOT NULL, samplerate INT NOT NULL, channels INT NOT NULL, passthrough_when_source_matches BOOLEAN NOT NULL, sort INT NOT NULL, add_to_new_stations BOOLEAN NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX stream_templates_slug_key ON stream_templates (slug)');
        $this->addSql('CREATE TABLE track_plays (id UUID NOT NULL, ended_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, started_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, raw_title TEXT NOT NULL, artist VARCHAR(500) DEFAULT NULL, title VARCHAR(500) DEFAULT NULL, extra JSONB NOT NULL, station_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX track_plays_station_started_idx ON track_plays (station_id, started_at)');
        $this->addSql('CREATE INDEX IDX_4013BEE021BDB235 ON track_plays (station_id)');
        $this->addSql('CREATE TABLE users (id UUID NOT NULL, email VARCHAR(180) NOT NULL, password_hash VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_login_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, name VARCHAR(120) NOT NULL, is_operator BOOLEAN NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX users_email_key ON users (email)');
        $this->addSql('ALTER TABLE alerts_sent ADD CONSTRAINT FK_7DD5681421BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE custom_hosts ADD CONSTRAINT FK_1BC09ED021BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE host_aliases ADD CONSTRAINT FK_68EE970821BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE host_aliases ADD CONSTRAINT FK_68EE9708D0ED463E FOREIGN KEY (stream_id) REFERENCES station_streams (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE invitations ADD CONSTRAINT FK_232710AE21BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE invitations ADD CONSTRAINT FK_232710AEA7B4A7E3 FOREIGN KEY (invited_by_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE memberships ADD CONSTRAINT FK_865A4776A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE memberships ADD CONSTRAINT FK_865A477621BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE migration_items ADD CONSTRAINT FK_6607FD3421BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE password_resets ADD CONSTRAINT FK_9EDAFEA1A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE relay_outputs ADD CONSTRAINT FK_40D91B2221BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE relay_outputs ADD CONSTRAINT FK_40D91B225DA0FB8 FOREIGN KEY (template_id) REFERENCES stream_templates (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE source_events ADD CONSTRAINT FK_E57872AC21BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE station_streams ADD CONSTRAINT FK_4659DFA421BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE station_streams ADD CONSTRAINT FK_4659DFA45DA0FB8 FOREIGN KEY (template_id) REFERENCES stream_templates (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE track_plays ADD CONSTRAINT FK_4013BEE021BDB235 FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE NOT DEFERRABLE');

        // Sitzungen der Weboberfläche (PdoSessionHandler)
        $this->addSql('CREATE TABLE sessions (sess_id VARCHAR(128) NOT NULL PRIMARY KEY, sess_data BYTEA NOT NULL, sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL)');
        $this->addSql('CREATE INDEX sessions_sess_lifetime_idx ON sessions (sess_lifetime)');

        // Startvorlagen für Streams
        $templates = [
            ['aac-low', 'HE-AAC v2 48 kbps', 'aac', 'he_v2', 48, false, 10],
            ['aac-high', 'AAC-LC 128 kbps', 'aac', 'lc', 128, false, 20],
            ['mp3', 'MP3 128 kbps', 'mp3', null, 128, true, 30],
        ];
        foreach ($templates as [$slug, $name, $codec, $profile, $bitrate, $passthrough, $sort]) {
            $this->addSql(
                'INSERT INTO stream_templates (id, slug, name, codec, aac_profile, bitrate, samplerate, channels, passthrough_when_source_matches, sort, add_to_new_stations) VALUES (:id, :slug, :name, :codec, :profile, :bitrate, 44100, 2, :passthrough, :sort, true)',
                ['id' => \Symfony\Component\Uid\Uuid::v7()->toRfc4122(), 'slug' => $slug, 'name' => $name, 'codec' => $codec, 'profile' => $profile, 'bitrate' => $bitrate, 'passthrough' => $passthrough ? 'true' : 'false', 'sort' => $sort],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sessions');
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE alerts_sent DROP CONSTRAINT FK_7DD5681421BDB235');
        $this->addSql('ALTER TABLE custom_hosts DROP CONSTRAINT FK_1BC09ED021BDB235');
        $this->addSql('ALTER TABLE host_aliases DROP CONSTRAINT FK_68EE970821BDB235');
        $this->addSql('ALTER TABLE host_aliases DROP CONSTRAINT FK_68EE9708D0ED463E');
        $this->addSql('ALTER TABLE invitations DROP CONSTRAINT FK_232710AE21BDB235');
        $this->addSql('ALTER TABLE invitations DROP CONSTRAINT FK_232710AEA7B4A7E3');
        $this->addSql('ALTER TABLE memberships DROP CONSTRAINT FK_865A4776A76ED395');
        $this->addSql('ALTER TABLE memberships DROP CONSTRAINT FK_865A477621BDB235');
        $this->addSql('ALTER TABLE migration_items DROP CONSTRAINT FK_6607FD3421BDB235');
        $this->addSql('ALTER TABLE password_resets DROP CONSTRAINT FK_9EDAFEA1A76ED395');
        $this->addSql('ALTER TABLE relay_outputs DROP CONSTRAINT FK_40D91B2221BDB235');
        $this->addSql('ALTER TABLE relay_outputs DROP CONSTRAINT FK_40D91B225DA0FB8');
        $this->addSql('ALTER TABLE source_events DROP CONSTRAINT FK_E57872AC21BDB235');
        $this->addSql('ALTER TABLE station_streams DROP CONSTRAINT FK_4659DFA421BDB235');
        $this->addSql('ALTER TABLE station_streams DROP CONSTRAINT FK_4659DFA45DA0FB8');
        $this->addSql('ALTER TABLE track_plays DROP CONSTRAINT FK_4013BEE021BDB235');
        $this->addSql('DROP TABLE alerts_sent');
        $this->addSql('DROP TABLE audit_events');
        $this->addSql('DROP TABLE custom_hosts');
        $this->addSql('DROP TABLE host_aliases');
        $this->addSql('DROP TABLE invitations');
        $this->addSql('DROP TABLE memberships');
        $this->addSql('DROP TABLE migration_items');
        $this->addSql('DROP TABLE password_resets');
        $this->addSql('DROP TABLE relay_outputs');
        $this->addSql('DROP TABLE settings');
        $this->addSql('DROP TABLE source_events');
        $this->addSql('DROP TABLE station_streams');
        $this->addSql('DROP TABLE stations');
        $this->addSql('DROP TABLE stream_templates');
        $this->addSql('DROP TABLE track_plays');
        $this->addSql('DROP TABLE users');
    }
}
