<?php

declare(strict_types=1);

namespace App\Sound\Infrastructure;

use App\Settings\Application\SettingsRegistry;
use App\Sound\Application\SoundPlans;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Der Scheduler tickt im kleinsten erlaubten Abstand; geprüft wird, sobald `planning.check_interval_seconds` vergangen ist.
 */
#[AsMessageHandler]
final readonly class CheckSoundPlansHandler
{
    private const LAST_CHECK_KEY = 'sound.last_plan_check';

    public function __construct(
        private SoundPlans $plans,
        private SettingsRegistry $settings,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    /** @return int|null Zahl der abgeschlossenen Pläne, null ohne Prüfung */
    public function __invoke(CheckSoundPlansMessage $message): ?int
    {
        $now = $this->clock->now()->getTimestamp();
        $item = $this->cache->getItem(self::LAST_CHECK_KEY);
        $last = $item->isHit() ? (int) $item->get() : 0;
        if ($now - $last + 1 < $this->settings->int('planning.check_interval_seconds')) {
            return null;
        }
        $finished = $this->plans->run();
        $item->set($now);
        $this->cache->save($item);

        return $finished;
    }
}
