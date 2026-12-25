<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Shared\Application\PlatformConfig;
use Doctrine\DBAL\Connection;

/**
 * Ordnet einen Abruf Sender und Stream zu, so wie der Verteiler (services/balancer/src/routing.rs): Auf der Adresse eines
 * Senders (<kürzel>.OUT_DOMAIN) gelten seine kurzen Formen, sonst Alias mit Host und Port, Alias mit Host, Alias mit
 * Port, danach der Mount (/{sender}/{stream}). Beide Seiten prüfen dieselbe Liste, tests/shared/listener-addresses.json.
 * Die Tabelle wird je Lieferung einmal gelesen.
 */
final class StreamResolver
{
    /** Segment über HLS, wie der Verteiler es ausliefert: /hls/{sender}/{qualität}/{nummer}.{endung}. */
    private const HLS_SEGMENT = '~^/hls/([a-z0-9_-]{1,64})/([a-z0-9_-]{1,40})/\d{1,19}\.[a-z0-9]{1,5}$~';
    /** Segment mit Bild, wie der Verteiler es ausliefert: /video/{sender}/{qualität}/{nummer}.ts. */
    private const VIDEO_SEGMENT = '~^/video/([a-z0-9_-]{1,64})/([a-z0-9_-]{1,40})/\d{1,19}\.ts$~';
    /** Sitzungsschlüssel im Link, wie der Verteiler ihn vergibt. */
    private const HLS_SESSION = '~^[A-Za-z0-9_-]{22}$~';

    /** @var array<string, array{station: string, stream: string}>|null Mount => Ziel */
    private ?array $mounts = null;
    /** @var array<string, string> Kürzel => Sender */
    private array $stations = [];
    /** @var list<array{host: ?string, port: ?int, path: string, station: string, stream: string}> */
    private array $aliases = [];
    /** @var array<string, list<array{station: string, stream: string}>> Kürzel => Shoutcast-kompatible Streams nach ihrer Nummer */
    private array $shoutcast = [];

    public function __construct(private readonly Connection $db, private readonly PlatformConfig $platform)
    {
    }

    public function reload(): void
    {
        $this->mounts = [];
        // Mount wie StationStream::mount(): /{sender}/{vorlage}
        $this->shoutcast = [];
        // Nummern wie RoutingTable::shoutcast_streams() im Verteiler: nur eingeschaltete Streams, MP3 zuerst, dann nach Kürzel.
        $rows = $this->db->fetchAllAssociative('SELECT s.id, s.station_id, s.enabled AND s.shoutcast AS numbered, st.slug AS station, t.slug AS template FROM station_streams s JOIN stations st ON st.id = s.station_id JOIN stream_templates t ON t.id = s.template_id ORDER BY t.codec <> \'mp3\', t.slug COLLATE "C"');
        foreach ($rows as $row) {
            $target = ['station' => (string) $row['station_id'], 'stream' => (string) $row['id']];
            $this->mounts[self::path($row['station'].'/'.$row['template'])] = $target;
            if ($row['numbered'] === true) {
                $this->shoutcast[(string) $row['station']][] = $target;
            }
        }
        $this->stations = array_map('strval', $this->db->fetchAllKeyValue('SELECT slug, id FROM stations'));
        $this->aliases = [];
        $rows = $this->db->fetchAllAssociative("SELECT host, port, path, station_id, stream_id FROM host_aliases WHERE target_kind = 'stream' AND stream_id IS NOT NULL");
        foreach ($rows as $row) {
            $this->aliases[] = [
                'host' => $row['host'] === null ? null : mb_strtolower((string) $row['host']),
                'port' => $row['port'] === null ? null : (int) $row['port'],
                'path' => self::path((string) $row['path']),
                'station' => (string) $row['station_id'],
                'stream' => (string) $row['stream_id'],
            ];
        }
    }

    /**
     * @return array{station: string, stream: ?string, variant?: string, video?: true}|null Stream bei einer Verbindung zu Icecast;
     *                                                                                       „variant“ (die Qualität) bei einem Segment über
     *                                                                                       HLS, dazu „video“ bei einem Segment mit Bild
     */
    public function resolve(ParsedAccess $access): ?array
    {
        if ($this->mounts === null) {
            $this->reload();
        }
        $path = self::path($access->path);
        // Segmente über HLS nennen den Sender im Pfad, auf jedem Namen (Origin, Hörer-Adresse, Edge-Server). Listen
        // sind kein Hören, und ein Segment ohne Sitzungsschlüssel liefert der Verteiler nicht aus.
        if (str_starts_with($path, '/hls/')) {
            if (preg_match(self::HLS_SEGMENT, $path, $m) !== 1 || preg_match(self::HLS_SESSION, $access->query['session'] ?? '') !== 1) {
                return null;
            }
            $station = $this->stations[$m[1]] ?? null;

            return $station === null ? null : ['station' => $station, 'stream' => null, 'variant' => $m[2]];
        }
        // Segmente mit Bild folgen denselben Regeln; sie zählen als Zuschauer, getrennt von den Hörern.
        if (str_starts_with($path, '/video/')) {
            if (preg_match(self::VIDEO_SEGMENT, $path, $m) !== 1 || preg_match(self::HLS_SESSION, $access->query['session'] ?? '') !== 1) {
                return null;
            }
            $station = $this->stations[$m[1]] ?? null;

            return $station === null ? null : ['station' => $station, 'stream' => null, 'variant' => $m[2], 'video' => true];
        }
        $slug = $this->platform->stationSlugFromOutHost($access->host);
        if ($slug !== null) {
            return $this->resolveOnStationHost($slug, $path, $access->query['sid'] ?? '');
        }
        [$host, $port] = [$access->host, $access->port];
        $candidates = [
            static fn (array $a): bool => $a['host'] === $host && $port !== null && $a['port'] === $port,
            static fn (array $a): bool => $a['host'] === $host && $a['port'] === null,
            static fn (array $a): bool => $a['host'] === null && $port !== null && $a['port'] === $port,
        ];
        foreach ($candidates as $matches) {
            foreach ($this->aliases as $alias) {
                if ($alias['path'] === $path && $matches($alias)) {
                    return ['station' => $alias['station'], 'stream' => $alias['stream']];
                }
            }
        }

        return $this->mounts[$path] ?? null;
    }

    /**
     * Kurze Formen auf der Adresse eines Senders: /{stream}, /{sender}/{stream} und die Pfade von Shoutcast (/, /stream,
     * /stream/{nummer}, dazu ?sid=).
     *
     * @return array{station: string, stream: string}|null
     */
    private function resolveOnStationHost(string $slug, string $path, string $sid): ?array
    {
        $segments = explode('/', substr($path, 1));
        $name = match (true) {
            \count($segments) === 1 => $segments[0],
            \count($segments) === 2 && $segments[0] === $slug => $segments[1],
            default => '',
        };
        $named = $name === '' ? null : ($this->mounts['/'.$slug.'/'.$name] ?? null);
        if ($named !== null) {
            return $named;
        }
        $number = match (true) {
            $path === '/', $path === '/stream' => $sid === '' ? '1' : $sid,
            \count($segments) === 2 && $segments[0] === 'stream' => $segments[1],
            default => '',
        };

        return ctype_digit($number) ? ($this->shoutcast[$slug][(int) $number - 1] ?? null) : null;
    }

    /** Klein, ohne „/“ am Ende und ohne die Endung „;…“, die Shoutcast-Player anhängen. */
    private static function path(string $path): string
    {
        return mb_strtolower('/'.trim(explode(';', $path, 2)[0], '/'));
    }
}
