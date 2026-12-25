<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;

/** Einstellungen des Dienstes „recorder“, gelesen beim Abgleich; fällt die Datenbank aus, gilt der letzte Stand. */
final readonly class RecorderOptions
{
    private const BYTES_PER_GB = 1_000_000_000;

    private function __construct(
        public RecorderTiming $timing,
        public int $refreshMs,
        public int $reconnectMs,
        public int $idleMs,
        public int $cleanupMs,
        public int $minFreeBytes,
        public int $stationMaxBytes,
        public int $defaultDays,
    ) {
    }

    public static function fromSettings(SettingsRegistry $settings): self
    {
        return self::from(RecorderTiming::fromSettings($settings), $settings->int(...));
    }

    /** Vorgaben, bis die Datenbank zum ersten Mal geantwortet hat. */
    public static function defaults(SettingsRegistry $settings): self
    {
        $default = static fn (string $key): int => (int) $settings->definition($key)->default;

        return self::from(new RecorderTiming($default('recording.file_minutes'), $default('recording.settle_seconds'), $default('recording.clock_check_seconds'), $default('recording.max_drift_seconds')), $default);
    }

    /** @param \Closure(string): int $value */
    private static function from(RecorderTiming $timing, \Closure $value): self
    {
        return new self(
            $timing,
            $value('recording.refresh_seconds') * 1000,
            $value('recording.reconnect_seconds') * 1000,
            $value('recording.idle_seconds') * 1000,
            $value('recording.cleanup_interval_minutes') * 60000,
            $value('recording.min_free_gb') * self::BYTES_PER_GB,
            $value('recording.station_max_gb') * self::BYTES_PER_GB,
            $value('recording.default_days'),
        );
    }
}
