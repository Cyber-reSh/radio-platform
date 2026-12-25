<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;

/** Zeitwerte des Mitschnitts aus den Einstellungen. */
final readonly class RecorderTiming
{
    public function __construct(
        /** Länge einer Datei; Dateien beginnen an einem Vielfachen davon, gerechnet ab Mitternacht (UTC). */
        public int $fileMinutes,
        /** So lange sammelt eine neue Verbindung, bis feststeht, wie weit der erste Ton zurückliegt. */
        public int $settleSeconds,
        /** Abstand, in dem Tonzeit und Uhr verglichen werden. */
        public int $clockCheckSeconds,
        /** Ab dieser Abweichung fehlt Ton: Es beginnt eine neue Datei mit der richtigen Zeit. */
        public int $maxDriftSeconds,
    ) {
    }

    public static function fromSettings(SettingsRegistry $settings): self
    {
        return new self(
            $settings->int('recording.file_minutes'),
            $settings->int('recording.settle_seconds'),
            $settings->int('recording.clock_check_seconds'),
            $settings->int('recording.max_drift_seconds'),
        );
    }
}
