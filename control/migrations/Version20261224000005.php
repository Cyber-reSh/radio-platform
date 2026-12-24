<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Einzelne Hörer je Stream, je Weg und für beides, vorab gerechnet; für den ganzen Sender bleibt stats_uniques. */
final class Version20261224000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistik: einzelne Hörer mit Filter vorab gerechnet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE stats_filtered_uniques (station_id UUID NOT NULL, scope VARCHAR(100) NOT NULL, period_kind VARCHAR(5) NOT NULL, period_start DATE NOT NULL, listeners INT NOT NULL, PRIMARY KEY (station_id, scope, period_kind, period_start), CONSTRAINT stats_filtered_uniques_kind_check CHECK (period_kind IN ('day', 'week', 'month')))");
        $this->addSql('ALTER TABLE stats_filtered_uniques ADD CONSTRAINT stats_filtered_uniques_station_fk FOREIGN KEY (station_id) REFERENCES stations (id) ON DELETE CASCADE');
        // Die vorhandenen Tage, Wochen und Monate aus den Sitzungen; neue rechnet die Verdichtung (Aggregator).
        $this->addSql(
            "INSERT INTO stats_filtered_uniques (station_id, scope, period_kind, period_start, listeners)
             SELECT station_id, scope, period_kind, period_start, count(*)
               FROM (SELECT u.station_id, u.period_kind, u.period_start, s.listener_key,
                            concat_ws(' ', 'stream:' || s.stream_id, 'channel:' || s.channel) AS scope
                       FROM stats_uniques u
                       JOIN (SELECT station_id, listener_key, started_at, ended_at, channel, COALESCE(streams->>0, '00000000-0000-0000-0000-000000000000') AS stream_id
                               FROM stats_sessions WHERE counted) s
                         ON s.station_id = u.station_id AND s.started_at < (u.period_start + ('1 ' || u.period_kind)::interval) AT TIME ZONE :zone
                            AND s.ended_at > u.period_start::timestamp AT TIME ZONE :zone
                      GROUP BY u.station_id, u.period_kind, u.period_start, s.listener_key,
                               GROUPING SETS ((s.stream_id), (s.channel), (s.stream_id, s.channel))) AS x
              GROUP BY 1, 2, 3, 4",
            ['zone' => date_default_timezone_get()],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE stats_filtered_uniques');
    }
}
