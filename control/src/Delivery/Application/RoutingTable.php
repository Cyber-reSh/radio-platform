<?php

declare(strict_types=1);

namespace App\Delivery\Application;

use App\Delivery\Domain\CustomHost;
use App\Delivery\Domain\HostAlias;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tabelle für den Verteiler (balancer): welche Adresse zu welchem Stream oder welcher Statusseite gehört.
 * Die Version ändert sich mit jedem Inhalt; der Verteiler übernimmt nur neue Versionen.
 */
final readonly class RoutingTable
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlatformConfig $platform,
    ) {
    }

    /**
     * @return array{version: string, origin_url: string, platform_host: string, streams: list<array<string, string|bool>>, hosts: list<array<string, string>>, aliases: list<array<string, mixed>>, out_domain: string, ingest_domains: list<string>, ingest: list<array{station: string, port: int}>}
     */
    public function build(): array
    {
        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findBy([], ['slug' => 'ASC']);
        $enabled = [];
        $streams = [];
        $ingest = [];
        foreach ($stations as $station) {
            if (!$station->isEnabled()) {
                continue;
            }
            $enabled[$station->slug()] = true;
            if ($station->sourceMode() === Station::SOURCE_PUSH) {
                $ingest[] = ['station' => $station->slug(), 'port' => $station->harborPort(), 'plain' => $station->isIngestPlainAllowed()];
            }
            foreach ($station->streams() as $stream) {
                if (!$stream->isEnabled()) {
                    continue;
                }
                $streams[] = [
                    'station' => $station->slug(),
                    'stream' => $stream->template()->slug(),
                    'mount' => $stream->mount(),
                    'mode' => $stream->deliveryMode(),
                    'name' => $station->name(),
                    'content_type' => $stream->template()->contentType(),
                    'shoutcast' => $stream->isShoutcast(),
                ];
            }
        }
        usort($streams, static fn (array $a, array $b): int => [$a['station'], $a['stream']] <=> [$b['station'], $b['stream']]);

        $hosts = [];
        /** @var list<CustomHost> $customHosts */
        $customHosts = $this->em->getRepository(CustomHost::class)->findBy([], ['host' => 'ASC']);
        foreach ($customHosts as $host) {
            // Geroutet wird erst, wenn der Sender den Besitz der Domain belegt hat (Issue 68).
            if (isset($enabled[$host->station()->slug()]) && $host->ownershipOk() === true) {
                $hosts[] = ['host' => $host->host(), 'station' => $host->station()->slug()];
            }
        }

        $aliases = [];
        /** @var list<HostAlias> $hostAliases */
        $hostAliases = $this->em->getRepository(HostAlias::class)->findBy([], ['path' => 'ASC']);
        foreach ($hostAliases as $alias) {
            $station = $alias->station()->slug();
            if (!isset($enabled[$station])) {
                continue;
            }
            $target = $alias->targetKind() === HostAlias::KIND_STREAM
                ? ['kind' => 'stream', 'station' => $station, 'stream' => $alias->stream()?->template()->slug()]
                : ['kind' => 'status', 'station' => $station, 'format' => $alias->statusFormat()];
            if ($target['kind'] === 'stream' && ($alias->stream() === null || !$alias->stream()->isEnabled())) {
                continue;
            }
            $aliases[] = ['host' => $alias->host(), 'port' => $alias->port(), 'path' => $alias->path(), 'target' => $target];
        }
        usort($aliases, static fn (array $a, array $b): int => [$a['host'] ?? '', $a['port'] ?? 0, $a['path']] <=> [$b['host'] ?? '', $b['port'] ?? 0, $b['path']]);

        $content = [
            'origin_url' => rtrim($this->platform->originPublicUrl, '/'),
            'platform_host' => mb_strtolower($this->platform->platformHost),
            'streams' => $streams,
            'hosts' => $hosts,
            'aliases' => $aliases,
            'out_domain' => $this->platform->outDomain,
            'ingest_domains' => array_values(array_filter([$this->platform->ingestDomain, $this->platform->ingestLegacyPort === null ? null : $this->platform->ingestLegacyDomain])),
            'ingest' => $ingest,
        ];

        return ['version' => hash('sha256', (string) json_encode($content, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE))] + $content;
    }
}
