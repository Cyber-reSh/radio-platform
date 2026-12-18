<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Shoutcast-kompatible Ausspielung je Stream, ab Werk aus. */
final class Version20261218000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Streams: Schalter für die Shoutcast-kompatible Ausspielung';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_streams ADD shoutcast BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_streams DROP shoutcast');
    }
}
