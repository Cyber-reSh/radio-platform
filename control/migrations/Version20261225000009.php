<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Edge-Server: Knotengruppen, gemeldete Server mit Prüfsummen ihrer Zugangsdaten und der Stand von eas und Consul. */
final class Version20261225000009 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Edge-Server: Knotengruppen, Server und Stand';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE node_groups (id UUID NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, capacity_tx_mbit INT NOT NULL, capacity_rx_mbit INT NOT NULL, scale_up_percent SMALLINT NOT NULL, scale_down_percent SMALLINT NOT NULL, min_active SMALLINT NOT NULL, max_nodes SMALLINT NOT NULL, min_spare SMALLINT NOT NULL, max_spare SMALLINT NOT NULL, server_type VARCHAR(32) NOT NULL, location VARCHAR(32) NOT NULL, name VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX node_groups_name_key ON node_groups (name)');
        $this->addSql('CREATE TABLE edge_nodes (id UUID NOT NULL, state VARCHAR(20) NOT NULL, state_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, addresses JSONB NOT NULL, tx_bps BIGINT DEFAULT NULL, rx_bps BIGINT DEFAULT NULL, listeners INT DEFAULT NULL, message VARCHAR(500) DEFAULT NULL, token_hash VARCHAR(64) DEFAULT NULL, relay_password_hash VARCHAR(64) DEFAULT NULL, credentials_issued_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, credentials_revoked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_reported_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, hostname VARCHAR(63) NOT NULL, node_group VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX edge_nodes_token_idx ON edge_nodes (token_hash)');
        $this->addSql('CREATE UNIQUE INDEX edge_nodes_hostname_key ON edge_nodes (hostname)');
        $this->addSql('CREATE TABLE edge_status (id SMALLINT NOT NULL, report_received_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, report_sent_at BIGINT DEFAULT NULL, report_groups JSONB NOT NULL, report_problems JSONB NOT NULL, kv_written_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, kv_error TEXT DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql("INSERT INTO edge_status (id, report_groups, report_problems) VALUES (1, '[]', '[]')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE edge_status');
        $this->addSql('DROP TABLE edge_nodes');
        $this->addSql('DROP TABLE node_groups');
    }
}
