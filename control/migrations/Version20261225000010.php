<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Edge-Server: Hörer je Mount aus dem Bericht von eas, für die Live-Zahlen je Stream. */
final class Version20261225000010 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Edge-Server: Hörer je Mount';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edge_nodes ADD mount_listeners JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edge_nodes DROP mount_listeners');
    }
}
