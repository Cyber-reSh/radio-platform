<?php

declare(strict_types=1);

namespace App\Stats\Application;

use Doctrine\DBAL\Connection;

/**
 * Ordnet einen Abruf Sender und Stream zu, in der Reihenfolge des Verteilers: Alias mit Host und Port, Alias mit Host,
 * Alias mit Port, danach der Mount (/{sender}/{stream}). Die Tabelle wird je Lieferung einmal gelesen.
 */
final class StreamResolver
{
    /** @var array<string, array{station: string, stream: string}>|null Mount => Ziel */
    private ?array $mounts = null;
    /** @var list<array{host: ?string, port: ?int, path: string, station: string, stream: string}> */
    private array $aliases = [];

    public function __construct(private readonly Connection $db)
    {
    }

    public function reload(): void
    {
        $this->mounts = [];
        // Mount wie StationStream::mount(): /{sender}/{vorlage}
        $rows = $this->db->fetchAllAssociative('SELECT s.id, s.station_id, st.slug AS station, t.slug AS template FROM station_streams s JOIN stations st ON st.id = s.station_id JOIN stream_templates t ON t.id = s.template_id');
        foreach ($rows as $row) {
            $this->mounts[self::path($row['station'].'/'.$row['template'])] = ['station' => (string) $row['station_id'], 'stream' => (string) $row['id']];
        }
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

    /** @return array{station: string, stream: string}|null */
    public function resolve(string $host, ?int $port, string $path): ?array
    {
        if ($this->mounts === null) {
            $this->reload();
        }
        $path = self::path($path);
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

    private static function path(string $path): string
    {
        return mb_strtolower('/'.trim($path, '/'));
    }
}
