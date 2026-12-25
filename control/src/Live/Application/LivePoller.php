<?php

declare(strict_types=1);

namespace App\Live\Application;

use App\Alerts\Application\SourceDownCheck;
use App\Edges\Application\EdgeListeners;
use App\Encoder\Application\SourceState;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Player\Application\CoverLookup;
use App\Recordings\Application\RecorderStatus;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fragt Icecast und den encoder-agent ab und legt je Sender einen LiveSnapshot im Cache ab.
 * Fällt eine Quelle aus, bleibt deren letzter Stand stehen; `updated_at` zeigt sein Alter.
 */
final readonly class LivePoller
{
    public const ENCODER_RUNNING = 'running';
    public const ENCODER_RESTARTING = 'restarting';
    public const ENCODER_STOPPED = 'stopped';
    public const ENCODER_UNKNOWN = 'unknown';

    private const KEY_PREFIX = 'live.';
    private const TIMEOUT_SECONDS = 5.0;

    public function __construct(
        private EntityManagerInterface $em,
        private HttpClientInterface $http,
        private CacheItemPoolInterface $cache,
        private PlatformConfig $platform,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private SettingsRegistry $settings,
        private SourceState $source,
        private SourceDownCheck $alerts,
        private CoverLookup $covers,
        private RecorderStatus $recorder,
        private EdgeListeners $edges,
    ) {
    }

    public function poll(): void
    {
        $now = $this->clock->now();
        $mounts = $this->icecastListeners();
        // Hörer an den Edge-Servern und deren Abrufe am Origin; ohne Edge-Server sind beide Listen leer.
        $edges = $mounts !== null ? $this->edges->perMount($now) : ['listeners' => [], 'relays' => []];
        $agent = $this->agentStatus();
        $openFallbacks = $agent !== null ? $this->alerts->openFallbacks() : [];
        $day = $now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
        $errorHours = $this->settings->int('live.stream_error_window_hours');
        $errorsSince = $now->modify(sprintf('-%d hours', $errorHours));
        $rejectedHours = $this->settings->int('live.rejected_login_window_hours');

        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findBy([], ['slug' => 'ASC']);
        foreach ($stations as $station) {
            $previous = $this->snapshot($station->slug());

            if ($mounts !== null) {
                $listeners = [];
                foreach ($station->streams() as $stream) {
                    if ($stream->isEnabled()) {
                        $mount = $stream->mount();
                        $listeners[$stream->template()->slug()] = max(0, ($mounts[$mount] ?? 0) - ($edges['relays'][$mount] ?? 0)) + ($edges['listeners'][$mount] ?? 0);
                    }
                }
                $total = array_sum($listeners);
                $peakBefore = $previous !== null && $previous->peakDay === $day ? $previous->peakToday : 0;
                $peak = max($peakBefore, $total);
                $updatedAt = $now;
            } else {
                $listeners = $previous->listeners ?? [];
                $total = $previous->listenersTotal ?? 0;
                $peak = $previous !== null && $previous->peakDay === $day ? $previous->peakToday : $total;
                $updatedAt = $previous?->updatedAt;
            }

            $encoder = $agent !== null ? ($agent[$station->slug()] ?? ['state' => self::ENCODER_STOPPED, 'restarts' => 0, 'fallback' => null, 'proven' => false]) : null;
            $fallback = $encoder !== null ? $encoder['fallback'] : $previous?->encoderFallback;

            $play = $this->currentPlay($station);

            $snapshot = new LiveSnapshot(
                $listeners,
                $total,
                $peak,
                $day,
                $this->source->isConnected($station),
                $play?->display(),
                $station->detectedFormat(),
                $station->sourceFormatMismatch(),
                $encoder['state'] ?? $previous->encoderState ?? self::ENCODER_UNKNOWN,
                $encoder['restarts'] ?? $previous->encoderRestarts ?? 0,
                $updatedAt,
                ...$this->streamErrors($station, $errorsSince, $errorHours),
                ...[...$this->rejectedLogins($station, $now->modify(sprintf('-%d hours', $rejectedHours)), $rejectedHours), $this->source->silence($station) !== null, $fallback, $play !== null ? $this->covers->cached($play->artist(), $play->title()) : null, $this->source->onAir($station), $this->source->reserve($station)],
            );
            $item = $this->cache->getItem(self::KEY_PREFIX.$station->slug());
            $item->set($snapshot->toArray());
            $this->cache->save($item);
            // Zuletzt, damit der Stand auch dann im Cache steht, wenn der Mailversand hängt.
            if ($encoder !== null && $station->isEnabled() && ($fallback !== null || ($encoder['proven'] && isset($openFallbacks[$station->id()->toRfc4122()])))) {
                $this->reportFallback($station, $fallback);
            }
        }
    }

    /** Alarm oder Entwarnung zur vorherigen Fassung; je Art höchstens ein Versuch innerhalb von `alerts.repeat_interval_seconds`. */
    private function reportFallback(Station $station, ?string $reason): void
    {
        $attempt = $this->cache->getItem(self::KEY_PREFIX.'fallback.'.$station->slug().($reason === null ? '.current' : '.open'));
        if ($attempt->isHit()) {
            return;
        }
        $this->cache->save($attempt->set(true)->expiresAfter($this->settings->int('alerts.repeat_interval_seconds')));
        $this->alerts->encoderFallback($station, $reason);
    }

    public function snapshot(string $slug): ?LiveSnapshot
    {
        $item = $this->cache->getItem(self::KEY_PREFIX.$slug);
        $data = $item->isHit() ? $item->get() : null;

        return \is_array($data) ? LiveSnapshot::fromArray($data) : null;
    }

    /**
     * Hörer je Mount aus Icecast `status-json.xsl`; null, wenn Icecast nicht antwortet.
     *
     * @return array<string, int>|null
     */
    private function icecastListeners(): ?array
    {
        $url = rtrim($this->platform->icecastInternalUrl, '/').'/status-json.xsl';
        try {
            $data = $this->http->request('GET', $url, ['timeout' => self::TIMEOUT_SECONDS])->toArray();
        } catch (\Throwable $e) {
            $this->logger->warning('Icecast unter {url} antwortet nicht ({reason}). Die Hörerzahlen bleiben auf dem letzten Stand.', ['url' => $url, 'reason' => $e->getMessage()]);

            return null;
        }
        $sources = $data['icestats']['source'] ?? [];
        if (\is_array($sources) && isset($sources['listenurl'])) {
            $sources = [$sources];
        }
        $mounts = [];
        foreach (\is_array($sources) ? $sources : [] as $source) {
            if (!\is_array($source) || !isset($source['listenurl'])) {
                continue;
            }
            $path = parse_url((string) $source['listenurl'], \PHP_URL_PATH);
            if (\is_string($path)) {
                $mounts[$path] = (int) ($source['listeners'] ?? 0);
            }
        }
        // Icecast zählt auch den Mitschnitt der Plattform als Hörer.
        foreach ($this->recorder->ownMounts($this->clock->now()) as $mount) {
            if (isset($mounts[$mount])) {
                $mounts[$mount] = max(0, $mounts[$mount] - 1);
            }
        }

        return $mounts;
    }

    /**
     * Zustand je Sender vom encoder-agent; null, wenn der Agent nicht antwortet.
     *
     * @return array<string, array{state: string, restarts: int, fallback: ?string, proven: bool}>|null
     */
    private function agentStatus(): ?array
    {
        $url = rtrim($this->platform->encoderAgentUrl, '/').'/status';
        try {
            $data = $this->http->request('GET', $url, ['timeout' => self::TIMEOUT_SECONDS])->toArray();
        } catch (\Throwable $e) {
            $this->logger->warning('Der encoder-agent unter {url} antwortet nicht ({reason}). Der Zustand der Encoder bleibt auf dem letzten Stand.', ['url' => $url, 'reason' => $e->getMessage()]);

            return null;
        }
        $states = [];
        foreach ($data as $entry) {
            if (\is_array($entry) && isset($entry['station'])) {
                $state = (string) ($entry['state'] ?? self::ENCODER_UNKNOWN);
                $states[(string) $entry['station']] = [
                    'state' => \in_array($state, [self::ENCODER_RUNNING, self::ENCODER_RESTARTING, self::ENCODER_STOPPED], true) ? $state : self::ENCODER_UNKNOWN,
                    'restarts' => (int) ($entry['restarts'] ?? 0),
                    'fallback' => \is_string($entry['fallback'] ?? null) && $entry['fallback'] !== '' ? $entry['fallback'] : null,
                    'proven' => ($entry['proven'] ?? false) === true,
                ];
            }
        }

        return $states;
    }

    /** @return array{int, int, ?\DateTimeImmutable, ?string} Anzahl im Fenster, Fenster in Stunden, Zeitpunkt und Adresse der letzten Ablehnung */
    private function rejectedLogins(Station $station, \DateTimeImmutable $since, int $hours): array
    {
        $query = fn (): \Doctrine\ORM\QueryBuilder => $this->em->createQueryBuilder()->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type = :type')->andWhere('e.occurredAt >= :since')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('type', SourceEvent::REJECTED)
            ->setParameter('since', $since, \Doctrine\DBAL\Types\Types::DATETIMETZ_IMMUTABLE);
        $count = (int) $query()->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
        $last = $count > 0 ? $query()->select('e')->orderBy('e.occurredAt', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending)->setMaxResults(1)->getQuery()->getOneOrNullResult() : null;
        $address = $last instanceof SourceEvent ? ($last->data()['address'] ?? null) : null;

        return [$count, $hours, $last instanceof SourceEvent ? $last->occurredAt() : null, \is_string($address) && $address !== '' ? $address : null];
    }

    /** @return array{int, int, ?\DateTimeImmutable} Anzahl im Fenster, Fenster in Stunden, Zeitpunkt der letzten Störung */
    private function streamErrors(Station $station, \DateTimeImmutable $since, int $hours): array
    {
        $row = $this->em->createQueryBuilder()
            ->select('COUNT(e.id) AS total', 'MAX(e.occurredAt) AS last')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type = :type')->andWhere('e.occurredAt >= :since')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('type', SourceEvent::STREAM_ERROR)
            ->setParameter('since', $since, \Doctrine\DBAL\Types\Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()->getSingleResult();
        $last = $row['last'] ?? null;

        return [(int) $row['total'], $hours, \is_string($last) ? new \DateTimeImmutable($last) : ($last instanceof \DateTimeImmutable ? $last : null)];
    }

    private function currentPlay(Station $station): ?TrackPlay
    {
        $play = $this->em->createQueryBuilder()
            ->select('p')->from(TrackPlay::class, 'p')
            ->where('p.station = :station')->andWhere('p.endedAt IS NULL')
            ->setParameter('station', $station->id(), 'uuid')
            ->orderBy('p.startedAt', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $play instanceof TrackPlay ? $play : null;
    }
}
