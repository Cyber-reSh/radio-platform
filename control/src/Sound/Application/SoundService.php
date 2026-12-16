<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Encoder\Application\ScriptRenderer;
use App\Settings\Application\SettingsRegistry;
use App\Sound\Domain\SoundSwitchPlan;
use App\Sound\Domain\StationSound;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Klang eines Senders: Werte laden und anlegen, an den Encoder schicken, Zustand für die Oberfläche.
 */
final readonly class SoundService
{
    public function __construct(
        private EntityManagerInterface $em,
        private SoundAgent $agent,
        private SoundPayload $payload,
        private ScriptRenderer $renderer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** Klang des Senders; beim ersten Zugriff mit der Voreinstellung „Radio“ angelegt. */
    public function soundOf(Station $station): StationSound
    {
        $sound = $this->em->getRepository(StationSound::class)->findOneBy(['station' => $station]);
        if ($sound === null) {
            $sound = new StationSound($station, $this->clock->now());
            $this->em->persist($sound);
        }

        return $sound;
    }

    /**
     * Schickt die gespeicherten Werte an den Encoder. Antwortet er nicht, gelten sie mit dem nächsten Abgleich.
     *
     * @return string|null Hinweis für die Oberfläche, wenn die Werte noch nicht im Encoder sind
     */
    public function push(Station $station): ?string
    {
        try {
            $this->agent->apply($station, $this->payload->forStation($station));
        } catch (SoundAgentException $e) {
            $this->logger->warning('Klangwerte für {station} gehen mit dem nächsten Abgleich an den Encoder: {reason}', ['station' => $station->slug(), 'reason' => $e->getMessage()]);

            return 'Gespeichert. Der Encoder hat die Werte noch nicht übernommen; sie gelten mit dem nächsten Abgleich. Grund: '.$e->getMessage();
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function state(Station $station, bool $canEdit): array
    {
        $sound = $this->soundOf($station);
        $plan = $this->em->getRepository(SoundSwitchPlan::class)->findOneBy(['station' => $station, 'status' => SoundSwitchPlan::STATUS_PENDING]);

        return [
            'enabled' => $station->isSoundEnabled(),
            'on_air' => $sound->onAir(),
            'draft' => $sound->draft(),
            'on_air_preset' => $sound->onAirPreset(),
            'draft_preset' => $sound->draftPreset(),
            'pending_draft' => $sound->hasPendingDraft(),
            'applied_at' => $sound->appliedAt()?->format(\DATE_ATOM),
            'applied_by' => $sound->appliedBy(),
            'switch_restarts' => $this->renderer->soundSwitchRestarts($station),
            'plan' => $plan?->toArray(),
            'can_edit' => $canEdit,
            'settings' => [
                'meter_interval_ms' => $this->settings->int('sound.meter_interval_ms'),
                'draft_debounce_ms' => $this->settings->int('sound.draft_debounce_ms'),
                'preview_idle_seconds' => $this->settings->int('sound.preview_idle_seconds'),
                'preview_max_seconds' => $this->settings->int('sound.preview_max_seconds'),
            ],
        ];
    }
}
