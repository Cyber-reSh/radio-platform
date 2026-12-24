<?php

declare(strict_types=1);

namespace App\Live\Application;

use App\Encoder\Application\SourceState;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;

/**
 * Bewertet den Live-Stand eines Senders für den Leitstand: ein Zustand wie die Icons der Oberfläche und die Gründe in Worten.
 * Störung (`error`) heißt, Hörer bekommen gerade nicht das Programm; Hinweis (`warn`) heißt, etwas wackelt oder ist unklar.
 */
final readonly class StationHealth
{
    public const STATE_OK = 'ok';
    public const STATE_WARN = 'warn';
    public const STATE_ERROR = 'error';
    public const STATE_OFF = 'off';

    public function __construct(private SettingsRegistry $settings)
    {
    }

    /** @return array{state: string, problems: list<string>, stale: bool} */
    public function assess(Station $station, ?LiveSnapshot $snapshot, \DateTimeImmutable $now): array
    {
        if (!$station->isEnabled()) {
            return ['state' => self::STATE_OFF, 'problems' => [], 'stale' => false];
        }
        if ($snapshot === null) {
            return ['state' => self::STATE_WARN, 'problems' => ['Noch keine Live-Daten'], 'stale' => false];
        }

        $errors = [];
        $warnings = [];
        $source = !$snapshot->sourceConnected ? 'Zuspielung getrennt' : ($snapshot->sourceSilent ? 'Zuspielung sendet nur Stille' : null);
        if ($snapshot->onAir === SourceState::RESERVE) {
            // Die Hörer hören ein Programm; die Zuspielung braucht trotzdem jemanden, der nach ihr sieht.
            $warnings[] = $source === null ? 'Reservequelle auf Sendung' : 'Reservequelle auf Sendung, '.$source;
        } elseif ($source !== null) {
            $errors[] = $source;
        }
        match ($snapshot->encoderState) {
            LivePoller::ENCODER_STOPPED => $errors[] = 'Encoder gestoppt',
            LivePoller::ENCODER_RESTARTING => $warnings[] = 'Encoder startet neu',
            LivePoller::ENCODER_RUNNING => null,
            default => $warnings[] = 'Zustand des Encoders unbekannt',
        };
        if ($snapshot->encoderFallback !== null) {
            $warnings[] = 'Letzte Änderung läuft nicht, vorherige Fassung auf Sendung';
        }
        if ($snapshot->sourceFormatMismatch) {
            $warnings[] = 'Zuspielung kommt in einem anderen Format';
        }

        $stale = $snapshot->updatedAt === null
            || $now->getTimestamp() - $snapshot->updatedAt->getTimestamp() > $this->settings->int('live.stale_after_seconds');
        if ($snapshot->updatedAt === null) {
            $warnings[] = 'Icecast hat noch nicht geantwortet';
        } elseif ($stale) {
            $warnings[] = 'Live-Daten veraltet';
        }

        $state = $errors !== [] ? self::STATE_ERROR : ($warnings !== [] ? self::STATE_WARN : self::STATE_OK);

        return ['state' => $state, 'problems' => [...$errors, ...$warnings], 'stale' => $stale];
    }
}
