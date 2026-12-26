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
        private \App\Encoder\Application\HlsLadder $hlsLadder,
        private \App\Settings\Application\SettingsRegistry $settings,
        private \App\Video\Application\VideoIngest $videoIngest,
    ) {
    }

    /**
     * @return array{version: string, origin_url: string, platform_host: string, streams: list<array<string, string|bool>>, hosts: list<array<string, string>>, aliases: list<array<string, mixed>>, out_domain: string, ingest_domains: list<string>, ingest: list<array{station: string, port: int}>, video: list<string>}
     */
    public function build(): array
    {
        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findBy([], ['slug' => 'ASC']);
        $enabled = [];
        $streams = [];
        $ingest = [];
        $hls = [];
        $variants = array_map(
            static fn (array $variant): array => ['variant' => $variant['variant'], 'codec' => $variant['codec'], 'bandwidth' => $variant['bandwidth']],
            $this->hlsLadder->variants(),
        );
        foreach ($stations as $station) {
            if (!$station->isEnabled()) {
                continue;
            }
            $enabled[$station->slug()] = true;
            if ($station->isHlsEnabled()) {
                $hls[] = ['station' => $station->slug(), 'variants' => $variants];
            }
            if ($station->acceptsPush()) {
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

        // Sender mit eingeschaltetem Video. Ihre Qualitäten nennt die Hauptliste, die die Annahme schreibt.
        $video = [];
        if ($this->videoIngest->available()) {
            /** @var list<\App\Video\Domain\VideoChannel> $channels */
            $channels = $this->em->getRepository(\App\Video\Domain\VideoChannel::class)->findBy(['enabled' => true]);
            foreach ($channels as $channel) {
                if (isset($enabled[$channel->station()->slug()])) {
                    $video[] = $channel->station()->slug();
                }
            }
            sort($video);
        }

        $content = [
            'origin_url' => rtrim($this->platform->originPublicUrl, '/'),
            'platform_host' => mb_strtolower($this->platform->platformHost),
            'streams' => $streams,
            'hosts' => $hosts,
            'aliases' => $aliases,
            'out_domain' => $this->platform->outDomain,
            'ingest_domains' => array_values(array_filter([$this->platform->ingestDomain, $this->platform->ingestLegacyPort === null ? null : $this->platform->ingestLegacyDomain])),
            'ingest' => $ingest,
            'hls' => $hls,
            'video' => $video,
            'hls_settings' => [
                'link_ttl_seconds' => $this->settings->int('hls.link_ttl_seconds'),
                'segment_seconds' => $this->settings->int('hls.segment_seconds'),
                'playlist_segments' => $this->settings->int('hls.playlist_segments'),
            ],
        ];

        return ['version' => hash('sha256', (string) json_encode($content, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE))] + $content;
    }
}
