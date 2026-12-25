<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Delivery\Domain\HostAlias;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\AccessLogParser;
use App\Stats\Application\ProcessResult;
use App\Stats\Infrastructure\ProcessIngestBatchHandler;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;

/**
 * Verarbeitung der Zeilen aus tests/Fixtures/stats/traefik-access.log (Format von Traefik 3.6, erfundene Adressen aus
 * Dokumentationsnetzen) mit den GeoIP-Testdaten aus tests/Fixtures/geoip.
 */
final class AccessLogProcessorTest extends ApiTestCase
{
    private const ORIGIN = ['Authorization' => 'Bearer test-ingest-origin-0123456789abcdef01'];

    protected function setUp(): void
    {
        parent::setUp();
        $station = $this->createStation('visador');
        $mp3 = $station->stream('mp3');
        self::assertNotNull($mp3);
        $this->em()->persist(new HostAlias($station, 'listen.visador.test', 8040, '/visador.mp3', HostAlias::KIND_STREAM, $mp3, null));
        $this->em()->flush();
    }

    public function testFixtureLinesBecomeConnections(): void
    {
        $result = $this->ingest($this->fixture());
        self::assertSame(6, $result->inserted, 'Hörer-Abrufe');
        self::assertSame(4, $result->ignored, 'Statusseite, Wiedergabeliste, Fehler 503, unbekannter Mount');
        self::assertSame(1, $result->excluded, 'curl');

        $src = $this->row('203.0.113.10');
        self::assertSame('radiode', $src['channel']);
        self::assertSame('VLC', $src['player']);
        self::assertSame('DE', $src['country']);
        self::assertSame('Mecklenburg-Vorpommern', $src['region']);
        self::assertSame('Wismar', $src['city']);
        self::assertSame(64500, $src['asn']);
        self::assertNull($src['excluded_reason']);
        self::assertSame('2026-12-16 20:00:00.123+00', $src['started_at']);
        self::assertSame('2026-12-16 20:10:00.123+00', $src['ended_at']);
        self::assertSame($this->streamId('mp3'), $src['stream_id']);

        $ipv6 = $this->row('2001:db8::42');
        self::assertSame('other', $ipv6['channel']);
        self::assertSame('Safari', $ipv6['player']);
        self::assertSame('Handy', $ipv6['device']);
        self::assertSame('AT', $ipv6['country']);
        self::assertSame(64502, $ipv6['asn']);
        self::assertSame('2026-12-16 20:30:00.623+00', $ipv6['ended_at']);

        $legacy = $this->row('203.0.113.200');
        self::assertSame($this->streamId('mp3'), $legacy['stream_id'], 'Alias auf Port 8040');
        self::assertSame('Winamp', $legacy['player']);
        self::assertSame('Lübeck', $legacy['city']);
        self::assertNull($legacy['site']);

        $web = $this->row('203.0.113.11');
        self::assertSame('radiode', $web['channel'], 'Referer radio.de');
        self::assertSame('radio.de', $web['site']);
        self::assertNull($web['referer'], 'Die volle Adresse der Webseite bleibt nicht gespeichert.');
        self::assertSame('Edge', $web['player']);
        self::assertSame('Rechner', $web['device']);
        self::assertSame($this->streamId('aac-low'), $web['stream_id']);

        self::assertSame('bot', $this->row('203.0.113.12')['excluded_reason']);
        self::assertNull($this->row('198.51.100.7')['excluded_reason'], 'AS 64501 steht nicht in der Vorgabe');
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM ingest_batches'));
        // Jede Adresse ist ein eigener Hörer: sechs Sitzungen, gezählt ohne curl.
        self::assertSame(6, $this->db()->fetchOne('SELECT count(*) FROM stats_sessions'));
        self::assertSame(5, $this->db()->fetchOne('SELECT count(*) FROM stats_sessions WHERE counted'));
        self::assertSame(['radio.de'], $this->db()->fetchFirstColumn('SELECT site FROM stats_sessions WHERE site IS NOT NULL'));
    }

    public function testIpIsNeverStored(): void
    {
        $this->ingest($this->fixture());
        $dump = implode("\n", [
            ...$this->db()->fetchFirstColumn('SELECT row_to_json(c)::text FROM stats_connections c'),
            ...$this->db()->fetchFirstColumn('SELECT row_to_json(s)::text FROM stats_sessions s'),
        ]);
        self::assertNotSame('', $dump);
        foreach (['203.0.113.', '2001:db8', '198.51.100.', '"ClientHost"'] as $needle) {
            self::assertStringNotContainsString($needle, $dump);
        }
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM ingest_batches'), 'Rohzeilen sind gelöscht');
    }

    public function testDuplicateLinesCountOnce(): void
    {
        $first = $this->ingest($this->fixture());
        $second = $this->ingest($this->fixture());
        self::assertSame(6, $first->inserted);
        self::assertSame(0, $second->inserted);
        self::assertSame(6, $second->duplicates);
        self::assertSame(6, $this->db()->fetchOne('SELECT count(*) FROM stats_connections'));
    }

    public function testListenerKeyIsStableWithinMonthOnly(): void
    {
        $line = $this->fixture()[0];
        $december = $this->ingest([$line, str_replace('"ClientPort":"40001"', '"ClientPort":"40099"', $line)]);
        self::assertSame(2, $december->inserted);
        $keys = $this->db()->fetchFirstColumn('SELECT DISTINCT listener_key FROM stats_connections');
        self::assertCount(1, $keys, 'Gleiche Adresse und gleicher Player im Monat ergeben einen Schlüssel');
        self::assertSame(64, \strlen((string) $keys[0]));

        $this->ingest([str_replace('2026-12-16T20:00:00', '2027-01-16T20:00:00', $line)]);
        self::assertCount(2, $this->db()->fetchFirstColumn('SELECT DISTINCT listener_key FROM stats_connections'), 'Neuer Monat, neuer Schlüssel');
        self::assertSame(2, $this->db()->fetchOne('SELECT count(*) FROM stats_listener_keys'));
    }

    public function testFiltersFollowSettings(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('stats.excluded_asns', ['64501'], null);
        $settings->set('stats.excluded_networks', ['203.0.113.128/25'], null);
        $settings->set('stats.bot_patterns', ['winamp'], null);
        $settings->set('stats.default_channel', 'web', null);
        $settings->set('stats.player_patterns', ['Telefon=iphone'], null);

        $result = $this->ingest($this->fixture());
        self::assertSame(6, $result->inserted);
        self::assertSame('asn', $this->row('198.51.100.7')['excluded_reason']);
        self::assertSame('bot', $this->row('203.0.113.200')['excluded_reason'], 'Muster vor Netz');
        self::assertNull($this->row('203.0.113.12')['excluded_reason'], 'curl steht nicht mehr in der Liste');
        self::assertSame('web', $this->row('2001:db8::42')['channel']);
        self::assertSame('Telefon', $this->row('2001:db8::42')['player']);
        self::assertNull($this->row('203.0.113.10')['player']);
    }

    public function testIgnoredPathsFollowSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.ignored_paths', ['*/aac-low'], null);
        $result = $this->ingest($this->fixture());
        self::assertSame(5, $result->inserted, 'aac-low zählt nicht mehr');
        self::assertSame(5, $result->ignored, 'die Statusseite zählt jetzt als Hörer-Abruf, landet aber bei keinem Mount');
    }

    public function testMissingUserAgentIsCountedUnlessFiltered(): void
    {
        $line = preg_replace('~,"request_User-Agent":"[^"]*"~', '', $this->fixture()[0]);
        self::assertIsString($line);
        self::assertNull($this->service(AccessLogParser::class)->parse($line)?->userAgent);
        $this->ingest([$line]);
        self::assertNull($this->db()->fetchOne('SELECT excluded_reason FROM stats_connections'));

        $this->service(SettingsRegistry::class)->set('stats.exclude_missing_user_agent', true, null);
        $this->ingest([str_replace('"ClientPort":"40001"', '"ClientPort":"40002"', $line)]);
        self::assertSame(['bot', null], $this->db()->fetchFirstColumn('SELECT excluded_reason FROM stats_connections ORDER BY excluded_reason NULLS LAST'));
    }

    public function testUnreadableLinesAreSkipped(): void
    {
        $result = $this->ingest(['kein json', '{"DownstreamStatus":200}', '[]']);
        self::assertSame(0, $result->inserted);
        self::assertSame(3, $result->ignored);
    }

    public function testThroughput(): void
    {
        $base = $this->fixture()[0];
        // STATS_THROUGHPUT_LINES erlaubt eine größere Messung von Hand, die CI nimmt die Vorgabe.
        $count = max(100, (int) (getenv('STATS_THROUGHPUT_LINES') ?: 2000));
        $lines = [];
        for ($i = 0; $i < $count; ++$i) {
            $lines[] = str_replace(['"ClientHost":"203.0.113.10"', '"RequestCount":1'], ['"ClientHost":"203.0.113.'.($i % 250).'"', '"RequestCount":'.($i + 10)], $base);
        }
        // Lieferungen zu 1000 Zeilen wie batch.max_events in Vector; gemessen werden Annahme und Verarbeitung.
        $start = hrtime(true);
        $inserted = 0;
        foreach (array_chunk($lines, 1000) as $chunk) {
            $inserted += $this->ingest($chunk)->inserted;
        }
        $seconds = (hrtime(true) - $start) / 1e9;
        self::assertSame($count, $inserted);
        if (getenv('STATS_THROUGHPUT_LINES') !== false) {
            fwrite(\STDERR, \sprintf("\n%d Zeilen in %.2f s, %d Zeilen je Sekunde\n", $count, $seconds, $count / $seconds));
        }
        // Großzügige Grenze für langsame CI-Rechner: mindestens 100 Zeilen je Sekunde. Sie fängt grobe Rückschritte
        // wie eine Abfrage je Zeile.
        self::assertGreaterThan(100.0, $count / $seconds, \sprintf('%d Zeilen in %.1f s', $count, $seconds));
    }

    /** @param list<string> $lines */
    private function ingest(array $lines): ProcessResult
    {
        $this->json('POST', '/api/ingest/access-log', array_map(static fn (string $l): array => ['node' => 'origin', 'line' => $l], $lines), self::ORIGIN);
        $this->assertStatus(202);
        $id = $this->db()->fetchOne('SELECT id FROM ingest_batches ORDER BY received_at DESC, id DESC LIMIT 1');
        self::assertIsString($id);
        $result = $this->service(ProcessIngestBatchHandler::class)(new ProcessIngestBatchMessage($id));
        self::assertInstanceOf(ProcessResult::class, $result);

        return $result;
    }

    /** @return list<string> */
    private function fixture(): array
    {
        $lines = file(__DIR__.'/../Fixtures/stats/traefik-access.log', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return $lines;
    }

    /**
     * Die Verbindung zur Zeile mit dieser Adresse. Die Adresse steht nicht in der Tabelle; zugeordnet wird über den
     * Hash der Zeile.
     *
     * @return array<string, mixed>
     */
    private function row(string $ip): array
    {
        foreach ($this->fixture() as $line) {
            if (str_contains($line, '"ClientHost":"'.$ip.'"')) {
                $row = $this->db()->fetchAssociative("SELECT *, to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.MS') || '+00' AS started_at, to_char(ended_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.MS') || '+00' AS ended_at FROM stats_connections WHERE line_hash = ?", [hash('sha256', $line)]);
                self::assertIsArray($row, 'Keine Verbindung für '.$ip);

                return $row;
            }
        }
        self::fail('Adresse '.$ip.' fehlt in der Testdatei.');
    }

    private function streamId(string $slug): string
    {
        return (string) $this->db()->fetchOne('SELECT s.id FROM station_streams s JOIN stream_templates t ON t.id = s.template_id WHERE t.slug = ?', [$slug]);
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }
}
