<?php

declare(strict_types=1);

namespace App\Live\Application;

use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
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
    ) {
    }

    public function poll(): void
    {
        $now = $this->clock->now();
        $mounts = $this->icecastListeners();
        $agent = $this->agentStatus();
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
                        $listeners[$stream->template()->slug()] = $mounts[$stream->mount()] ?? 0;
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

            $encoder = $agent !== null ? ($agent[$station->slug()] ?? ['state' => self::ENCODER_STOPPED, 'restarts' => 0]) : null;

            $snapshot = new LiveSnapshot(
                $listeners,
                $total,
                $peak,
                $day,
                $this->sourceConnected($station),
                $this->currentTitle($station),
                $station->detectedFormat(),
                $station->sourceFormatMismatch(),
                $encoder['state'] ?? $previous->encoderState ?? self::ENCODER_UNKNOWN,
                $encoder['restarts'] ?? $previous->encoderRestarts ?? 0,
                $updatedAt,
                ...$this->streamErrors($station, $errorsSince, $errorHours),
                ...$this->rejectedLogins($station, $now->modify(sprintf('-%d hours', $rejectedHours)), $rejectedHours),
            );
            $item = $this->cache->getItem(self::KEY_PREFIX.$station->slug());
            $item->set($snapshot->toArray());
            $this->cache->save($item);
        }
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

        return $mounts;
    }

    /**
     * Zustand je Sender vom encoder-agent; null, wenn der Agent nicht antwortet.
     *
     * @return array<string, array{state: string, restarts: int}>|null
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
                ];
            }
        }

        return $states;
    }

    private function sourceConnected(Station $station): bool
    {
        $last = $this->em->createQueryBuilder()
            ->select('e')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type IN (:types)')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('types', [SourceEvent::CONNECTED, SourceEvent::DISCONNECTED])
            ->orderBy('e.occurredAt', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $last instanceof SourceEvent && $last->type() === SourceEvent::CONNECTED;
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

    private function currentTitle(Station $station): ?string
    {
        $play = $this->em->createQueryBuilder()
            ->select('p')->from(TrackPlay::class, 'p')
            ->where('p.station = :station')->andWhere('p.endedAt IS NULL')
            ->setParameter('station', $station->id(), 'uuid')
            ->orderBy('p.startedAt', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $play instanceof TrackPlay ? $play->display() : null;
    }
}
