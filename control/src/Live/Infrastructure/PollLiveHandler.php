<?php

declare(strict_types=1);

namespace App\Live\Infrastructure;

use App\Live\Application\ListenerSampler;
use App\Live\Application\LivePoller;
use App\Settings\Application\SettingsRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Der Scheduler tickt im kleinsten erlaubten Abstand; abgefragt wird erst, wenn `live.poll_interval_seconds` vergangen ist.
 * So wirkt eine geänderte Einstellung spätestens nach dem nächsten Takt.
 */
#[AsMessageHandler]
final readonly class PollLiveHandler
{
    private const LAST_POLL_KEY = 'live.last_poll';

    public function __construct(
        private LivePoller $poller,
        private ListenerSampler $sampler,
        private SettingsRegistry $settings,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PollLiveMessage $message): bool
    {
        $now = $this->clock->now()->getTimestamp();
        $item = $this->cache->getItem(self::LAST_POLL_KEY);
        $last = $item->isHit() ? (int) $item->get() : 0;
        // Eine Sekunde Spielraum, damit der Takt des Schedulers nicht knapp daneben liegt.
        if ($now - $last + 1 < $this->settings->int('live.poll_interval_seconds')) {
            return false;
        }
        $this->poller->poll();
        // Hörerproben für die Planung; die Abfrage selbst ist dann schon abgelegt.
        $this->sampler->sample();
        $item->set($now);
        $this->cache->save($item);

        return true;
    }
}
