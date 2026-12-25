<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** HLS je Sender: aus, bis der Sender es einschaltet. */
final class Version20261225000011 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'HLS je Sender ein- und ausschaltbar';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations ADD hls_enabled BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stations DROP hls_enabled');
    }
}
