<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prüft, ob alle eingeschalteten Mitschnitte laufen. Maßgeblich ist der Ton in den Dateien: Ein Dienst, der immer wieder
 * neu startet, meldet jedes Mal einen frischen Stand und bringt trotzdem nichts auf die Platte.
 */
final readonly class RecordingHealth
{
    public function __construct(
        private EntityManagerInterface $em,
        private RecordingMonitor $monitor,
        private RecordingStore $store,
        private SettingsRegistry $settings,
    ) {
    }

    /** @return list<RecordingOutage> nach Namen des Senders */
    public function outages(\DateTimeImmutable $now): array
    {
        $limit = \sprintf('+%d minutes', $this->settings->int('alerts.recording_silent_minutes'));
        $outages = [];
        foreach ($this->stations() as $station) {
            $state = $this->monitor->state($station, $now);
            $lastMs = $this->store->lastEndMs($station->id()->toRfc4122());
            $lastSoundAt = $lastMs === null ? null : RecordingTime::local($lastMs);
            // Nach einer Änderung am Sender beginnt die Frist neu: So lange darf der Mitschnitt zum Anlaufen brauchen.
            $overdueSince = $state->key === RecordingState::PAUSED ? $state->since ?? $now : max($station->updatedAt(), $lastSoundAt ?? $station->updatedAt())->modify($limit);
            if ($overdueSince <= $now) {
                $outages[] = new RecordingOutage($station->name(), self::reason($state), $lastSoundAt, $overdueSince);
            }
        }

        return $outages;
    }

    /** Hat jeder eingeschaltete Mitschnitt seit $since neuen Ton? Ohne eingeschalteten Mitschnitt: nein. */
    public function hasSoundSince(\DateTimeImmutable $since): bool
    {
        $stations = $this->stations();
        foreach ($stations as $station) {
            if (($this->store->lastEndMs($station->id()->toRfc4122()) ?? 0) <= RecordingTime::ms($since)) {
                return false;
            }
        }

        return $stations !== [];
    }

    /** @return array{state: string, label: string, message: string}|null Stand für den Leitstand; null, wenn kein Sender mitschneidet */
    public function summary(\DateTimeImmutable $now): ?array
    {
        $count = \count($this->stations());
        if ($count === 0) {
            return null;
        }
        $outages = $this->outages($now);
        if ($outages === []) {
            return ['state' => 'ok', 'label' => 'läuft', 'message' => $count === 1 ? 'Der Mitschnitt eines Senders läuft.' : \sprintf('Die Mitschnitte von %d Sendern laufen.', $count)];
        }

        return [
            'state' => 'error',
            'label' => $count === 1 ? 'steht' : \sprintf('steht bei %d von %d', \count($outages), $count),
            'message' => implode(' ', array_map(static fn (RecordingOutage $o): string => $o->station.': '.$o->message, $outages)),
        ];
    }

    /** @return list<Station> */
    private function stations(): array
    {
        return $this->em->getRepository(Station::class)->findBy(['recordingEnabled' => true, 'enabled' => true], ['name' => 'ASC']);
    }

    private static function reason(RecordingState $state): string
    {
        return match ($state->key) {
            RecordingState::STARTING => 'Der Dienst „recorder“ hat den Sender noch nicht übernommen. Sieh mit „docker compose logs recorder“ in sein Protokoll.',
            RecordingState::RECORDING => 'Der Dienst „recorder“ meldet eine laufende Aufnahme, in den Dateien kommt aber nichts an. Sieh mit „docker compose logs recorder“ in sein Protokoll.',
            default => $state->message ?? 'Der Grund ist unbekannt. Sieh mit „docker compose logs recorder“ in das Protokoll des Dienstes.',
        };
    }
}
