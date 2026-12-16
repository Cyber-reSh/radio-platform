<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Settings\Application\SettingsRegistry;
use App\Sound\Domain\StationSound;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Klangwerte eines Senders in der Form, die das Liquidsoap-Skript mit `sound.apply` liest. Sie stehen neben dem Skript
 * und zählen nicht zu dessen Hash, damit eine Änderung den Sender nicht neu startet.
 */
final readonly class SoundPayload
{
    /** JSON-Optionen: Liquidsoap liest nur Zahlen mit Nachkommastelle als float. */
    public const JSON_FLAGS = \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
    ) {
    }

    /**
     * @return array{on_air: array<string, float>, draft: array<string, float>, active: bool, ramp_ms: float, draft_ramp_ms: float, meter_window_ms: float, meter_hold_seconds: float, preview_idle_seconds: float}
     */
    public function forStation(Station $station): array
    {
        $sound = $this->em->getRepository(StationSound::class)->findOneBy(['station' => $station]);
        $onAir = $sound?->onAir() ?? SoundParameters::complete(SoundParameters::presets()[SoundParameters::initialPreset()]['values']);
        $draft = $sound?->draft() ?? $onAir;

        return [
            'on_air' => SoundParameters::effective($onAir),
            'draft' => SoundParameters::effective($draft),
            'active' => $station->isSoundEnabled(),
            'ramp_ms' => (float) $this->settings->int('sound.apply_ramp_ms'),
            'draft_ramp_ms' => (float) $this->settings->int('sound.draft_ramp_ms'),
            'meter_window_ms' => (float) $this->settings->int('sound.meter_interval_ms'),
            'meter_hold_seconds' => (float) $this->settings->int('sound.meter_hold_seconds'),
            'preview_idle_seconds' => (float) $this->settings->int('sound.preview_idle_seconds'),
        ];
    }
}
