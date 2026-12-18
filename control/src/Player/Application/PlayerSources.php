<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Player\Domain\PlayerWidget;
use App\Settings\Application\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Alle src-Kennungen der Player. Die Statistik zählt sie als Verbreitungsweg; die Liste wird höchstens alle
 * player.sources_refresh_seconds neu gelesen, damit die Auswertung des Zugriffsprotokolls schnell bleibt.
 */
final class PlayerSources
{
    /** @var array<string, true> */
    private array $sources = [];
    private int $loadedAt = -1;

    public function __construct(private readonly EntityManagerInterface $em, private readonly ClockInterface $clock, private readonly SettingsRegistry $settings)
    {
    }

    public function has(string $src): bool
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->loadedAt < 0 || $now - $this->loadedAt >= $this->settings->int('player.sources_refresh_seconds')) {
            $rows = $this->em->createQueryBuilder()->select('p.src')->from(PlayerWidget::class, 'p')->getQuery()->getSingleColumnResult();
            $this->sources = array_fill_keys(array_map('strval', $rows), true);
            $this->loadedAt = $now;
        }

        return isset($this->sources[$src]);
    }
}
