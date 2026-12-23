<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sitzungen je Stunde, die schon vorher begannen. Mit ihnen lässt sich die Hördauer je Sitzung für jeden Abschnitt
 * richtig teilen. Vorhandene Stunden werden aus den gespeicherten Sitzungen ergänzt.
 */
final class Version20261224000002 extends AbstractMigration
{
    public const FILL = <<<'SQL'
        UPDATE stats_hourly h SET carried_sessions = x.carried
          FROM (
                SELECT station_id, stream_id, channel, country, region, hour, count(*) AS carried
                  FROM (
                        SELECT station_id, COALESCE(streams->>0, '00000000-0000-0000-0000-000000000000')::uuid AS stream_id, channel,
                               COALESCE(country, '') AS country, COALESCE(region, '') AS region, duration_seconds,
                               floor(extract(epoch FROM started_at))::bigint AS s
                          FROM stats_sessions WHERE counted
                       ) AS sessions
                 CROSS JOIN LATERAL generate_series(to_timestamp((s / 3600 + 1) * 3600), to_timestamp(s + duration_seconds - 1), interval '1 hour') AS hour
                 GROUP BY station_id, stream_id, channel, country, region, hour
               ) AS x
         WHERE h.station_id = x.station_id AND h.stream_id = x.stream_id AND h.hour = x.hour
           AND h.channel = x.channel AND h.country = x.country AND h.region = x.region
        SQL;

    public function getDescription(): string
    {
        return 'Statistik: weiterlaufende Sitzungen je Stunde';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_hourly ADD carried_sessions INT DEFAULT 0 NOT NULL');
        $this->addSql(self::FILL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stats_hourly DROP carried_sessions');
    }
}
