<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Encoder\Domain\TrackPlay;
use App\Live\Application\LivePoller;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Sound\Application\SoundAgent;
use App\Sound\Application\SoundAgentException;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/** Was gerade läuft, was davor lief, und die Pegel für den Player. */
final readonly class NowPlaying
{
    public function __construct(
        private EntityManagerInterface $em,
        private LivePoller $poller,
        private SettingsRegistry $settings,
        private CoverLookup $covers,
        private SoundAgent $sound,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function for(Station $station, int $historyLength, bool $withListeners): array
    {
        $branding = $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]);
        $snapshot = $this->poller->snapshot($station->slug());
        // Ausgeblendete Titel zählen nicht auf den Verlauf: Reicht eine Seite nicht, folgt die nächste.
        $page = $historyLength + 1;
        $scan = max($page, $this->settings->int('player.history_scan'));
        $track = null;
        $history = [];
        for ($offset = 0; $offset < $scan; $offset += $page) {
            $plays = $this->plays($station, $offset, min($page, $scan - $offset));
            foreach ($plays as $index => $play) {
                $running = $offset === 0 && $index === 0 && $play->endedAt() === null;
                if ($this->ignored($play)) {
                    continue;
                }
                if ($running) {
                    $track = $this->track($play, true);
                } elseif (\count($history) < $historyLength) {
                    $history[] = $this->track($play, false);
                }
            }
            if (\count($history) >= $historyLength || \count($plays) < $page) {
                break;
            }
        }

        return [
            'station' => [
                'name' => $station->name(),
                'has_logo' => $branding instanceof StationBranding && $branding->logo() !== null,
                'color' => $branding instanceof StationBranding ? $branding->brandColor() : null,
            ],
            'live' => $snapshot->sourceConnected ?? false,
            'track' => $track,
            'history' => $history,
            'listeners' => $withListeners ? ($snapshot->listenersTotal ?? 0) : null,
        ];
    }

    /** @return list<TrackPlay> neueste zuerst */
    private function plays(Station $station, int $offset, int $limit): array
    {
        /** @var list<TrackPlay> */
        return $this->em->createQueryBuilder()
            ->select('p')->from(TrackPlay::class, 'p')
            ->where('p.station = :station')->setParameter('station', $station->id(), 'uuid')
            ->orderBy('p.startedAt', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Descending)
            ->setFirstResult($offset)->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /**
     * Pegel der Sendung aus der Messung des Encoders (dBFS bzw. LUFS), kurz zwischengespeichert.
     *
     * @return array{peak: float|null, momentary: float|null, at: string}
     */
    public function levels(Station $station): array
    {
        // Der Zwischenspeicher rechnet in Sekunden; die Frist in Millisekunden prüft die Uhr selbst.
        $maxAge = $this->settings->int('player.levels_cache_ms');
        $nowMs = (int) $this->clock->now()->format('Uv');
        $item = $this->cache->getItem('player_levels_'.$station->slug());
        $stored = $item->isHit() ? $item->get() : null;
        if (\is_array($stored) && isset($stored['stored_ms'], $stored['levels']) && $nowMs - (int) $stored['stored_ms'] < $maxAge) {
            /** @var array{peak: float|null, momentary: float|null, at: string} */
            return $stored['levels'];
        }
        try {
            $air = $this->sound->meters($station)['air'] ?? [];
        } catch (SoundAgentException) {
            $air = [];
        }
        $levels = [
            'peak' => self::number(\is_array($air) ? ($air['peak'] ?? null) : null),
            'momentary' => self::number(\is_array($air) ? ($air['momentary'] ?? null) : null),
            'at' => $this->clock->now()->format('Y-m-d\\TH:i:s.vP'),
        ];
        $item->set(['stored_ms' => $nowMs, 'levels' => $levels])->expiresAfter((int) ceil($maxAge / 1000) + 1);
        $this->cache->save($item);

        return $levels;
    }

    private function ignored(TrackPlay $play): bool
    {
        $text = mb_strtolower($play->display());
        if (trim($text) === '') {
            return true;
        }
        foreach ($this->settings->list('player.title_ignore_patterns') as $pattern) {
            if ($pattern !== '' && str_contains($text, mb_strtolower((string) $pattern))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function track(TrackPlay $play, bool $lookup): array
    {
        $artist = $play->artist();
        $title = $play->title() ?? $play->rawTitle();

        return [
            'artist' => $artist,
            'title' => $title,
            'cover_url' => $lookup ? $this->covers->find($artist, $play->title()) : $this->covers->cached($artist, $play->title()),
            'started_at' => $play->startedAt()->format(\DATE_ATOM),
        ];
    }

    private static function number(mixed $value): ?float
    {
        return \is_int($value) || \is_float($value) ? round((float) $value, 1) : null;
    }
}
