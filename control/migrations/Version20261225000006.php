<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Name der Webseite, über die jemand hört (Issue 179). */
final class Version20261225000006 extends AbstractMigration
{
    /** Übernimmt den Namen aus den bisher gespeicherten Adressen; IP-Adressen und Rechner im Haus bleiben leer. */
    public const FILL = <<<'SQL'
        UPDATE %1$s SET site = regexp_replace(x.host, '^www\.(?=.+\.)', '')
          FROM (SELECT DISTINCT referer, lower(substring(referer FROM '(?i)^https?://(?:[^/@]*@)?([^/:?#]+)')) AS host FROM %1$s WHERE referer IS NOT NULL) AS x
         WHERE %1$s.referer = x.referer AND x.host ~ '^([a-z0-9_-]+\.)+[a-z][a-z0-9-]*[a-z0-9]$' AND length(x.host) <= 253
        SQL;

    public function getDescription(): string
    {
        return 'Statistik: Name der einbettenden Webseite';
    }

    public function up(Schema $schema): void
    {
        foreach (['stats_connections', 'stats_sessions'] as $table) {
            $this->addSql('ALTER TABLE '.$table.' ADD site VARCHAR(253) DEFAULT NULL');
            $this->addSql(\sprintf(self::FILL, $table));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_connections DROP site');
        $this->addSql('ALTER TABLE stats_sessions DROP site');
    }
}
