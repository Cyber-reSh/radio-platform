<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;

/** Beurteilt, ob der Mitschnitt eines Senders läuft: aus seiner Einstellung und dem Stand, den der Dienst „recorder“ meldet. */
final readonly class RecordingMonitor
{
    private const CHECK_SERVICE = 'Prüfe auf dem Server mit „deploy.sh status“, ob der Dienst „recorder“ läuft.';

    public function __construct(private RecorderStatus $status, private RecordingPlan $plan, private SettingsRegistry $settings)
    {
    }

    public function state(Station $station, \DateTimeImmutable $now): RecordingState
    {
        if (!$station->isRecordingEnabled()) {
            return new RecordingState(RecordingState::OFF);
        }
        if (!$station->isEnabled()) {
            return new RecordingState(RecordingState::OFF, 'Der Sender ist ausgeschaltet, deshalb läuft auch kein Mitschnitt.');
        }
        if ($this->plan->stream($station) === null) {
            return new RecordingState(RecordingState::WAITING, 'Der Sender hat keinen eingeschalteten Hörer-Stream. Schalte unter „Hörer-Streams“ einen ein.', $station->updatedAt());
        }
        $report = $this->status->read();
        if ($report === null) {
            return new RecordingState(RecordingState::SILENT, 'Der Dienst für den Mitschnitt hat sich noch nicht gemeldet. '.self::CHECK_SERVICE, $station->updatedAt());
        }
        if (!$this->status->isFresh($report, $now)) {
            return new RecordingState(RecordingState::SILENT, \sprintf('Der Dienst für den Mitschnitt meldet sich seit dem %s nicht mehr. %s',
                $report->at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y \u\m H:i \U\h\r'), self::CHECK_SERVICE), $report->at);
        }
        $own = $report->station($station->id()->toRfc4122());
        if ($own === null) {
            return new RecordingState(RecordingState::STARTING, \sprintf('Der Mitschnitt beginnt mit dem nächsten Abgleich, spätestens nach %d Sekunden.', $this->settings->int('recording.refresh_seconds')), $station->updatedAt());
        }

        return new RecordingState(match ($own->state) {
            StationRecordingReport::RECORDING => RecordingState::RECORDING,
            StationRecordingReport::PAUSED => RecordingState::PAUSED,
            default => RecordingState::WAITING,
        }, $own->message, $own->since);
    }
}
