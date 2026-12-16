<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Accounts\Domain\User;
use App\Live\Application\ListenerSampler;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Sound\Domain\SoundSwitchPlan;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ein- und Ausschalten der Klangbearbeitung auf Sendung: sofort oder geplant, und das Ausführen fälliger Pläne.
 */
final readonly class SoundPlans
{
    public function __construct(
        private EntityManagerInterface $em,
        private SoundService $sound,
        private ListenerSampler $listeners,
        private QuietestTime $quietest,
        private AuditRecorder $audit,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function pending(Station $station): ?SoundSwitchPlan
    {
        return $this->em->getRepository(SoundSwitchPlan::class)->findOneBy(['station' => $station, 'status' => SoundSwitchPlan::STATUS_PENDING]);
    }

    /**
     * Schaltet sofort um.
     *
     * @return string|null Hinweis, wenn der Encoder die Werte noch nicht übernommen hat
     */
    public function switchNow(Station $station, bool $enabled, ?User $actor, string $reason): ?string
    {
        $station->setSoundEnabled($enabled);
        $station->touch($this->clock->now());
        $this->audit->record($actor, $enabled ? 'sound.enabled' : 'sound.disabled', 'station', $station->slug(), ['reason' => $reason]);
        $this->em->flush();

        return $this->sound->push($station);
    }

    /**
     * Legt einen Plan an. Ein offener Plan desselben Senders wird ersetzt.
     *
     * @param array{run_at?: ?\DateTimeImmutable, window_start?: ?\DateTimeImmutable, window_end?: ?\DateTimeImmutable, on_deadline?: string, early_when_empty?: bool} $options
     */
    public function plan(Station $station, bool $enabled, string $mode, array $options, User $actor): SoundSwitchPlan
    {
        $now = $this->clock->now();
        $latest = $now->modify(\sprintf('+%d hours', $this->settings->int('planning.max_window_hours')));
        $runAt = $options['run_at'] ?? null;
        $start = $options['window_start'] ?? null;
        $end = $options['window_end'] ?? null;
        $onDeadline = $options['on_deadline'] ?? SoundSwitchPlan::ON_DEADLINE_RUN;

        if ($station->isSoundEnabled() === $enabled) {
            throw ApiException::conflict('already_in_state', $enabled ? 'Die Bearbeitung ist auf Sendung schon an.' : 'Die Bearbeitung ist auf Sendung schon aus.');
        }
        $tooLate = sprintf('Das liegt zu weit in der Zukunft. Planen geht bis %s (Einstellung „planning.max_window_hours“).', $latest->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y H:i'));
        switch ($mode) {
            case SoundSwitchPlan::MODE_AT:
                if ($runAt === null || $runAt <= $now) {
                    throw ApiException::invalid('Gib eine Uhrzeit in der Zukunft an.', ['run_at' => 'Gib eine Uhrzeit in der Zukunft an.']);
                }
                if ($runAt > $latest) {
                    throw ApiException::invalid($tooLate, ['run_at' => $tooLate]);
                }
                $start = $end = null;
                break;
            case SoundSwitchPlan::MODE_QUIETEST:
            case SoundSwitchPlan::MODE_NO_LISTENERS:
                $start ??= $now;
                if ($end === null || $end <= $start || $end <= $now) {
                    throw ApiException::invalid('Das Ende des Zeitfensters muss nach dem Beginn und in der Zukunft liegen.', ['window_end' => 'Das Ende des Zeitfensters muss nach dem Beginn und in der Zukunft liegen.']);
                }
                if ($end > $latest) {
                    throw ApiException::invalid($tooLate, ['window_end' => $tooLate]);
                }
                if ($mode === SoundSwitchPlan::MODE_QUIETEST) {
                    $suggestion = $this->suggestion($station, max($start, $now), $end);
                    if ($suggestion === null) {
                        throw ApiException::conflict('no_history', 'Für diesen Sender gibt es noch keinen Hörerverlauf. Wähle „sobald niemand zuhört“ oder eine feste Uhrzeit.');
                    }
                    $runAt = $suggestion['at'];
                } else {
                    $runAt = null;
                }
                break;
            default:
                throw ApiException::invalid('Unbekannte Art der Planung. Erlaubt sind now, at, quietest und no_listeners.');
        }

        $previous = $this->pending($station);
        $previous?->finish(SoundSwitchPlan::STATUS_CANCELLED, 'Durch einen neuen Plan ersetzt.', null, $now);
        $plan = new SoundSwitchPlan($station, $enabled, $mode, $runAt, $start, $end, $onDeadline, $options['early_when_empty'] ?? true, $actor->name(), $now);
        $this->em->persist($plan);
        $this->audit->record($actor, 'sound.switch_planned', 'station', $station->slug(), ['enabled' => $enabled, 'mode' => $mode, 'run_at' => $runAt?->format(\DATE_ATOM), 'window_end' => $end?->format(\DATE_ATOM)]);
        $this->em->flush();

        return $plan;
    }

    public function cancel(Station $station, User $actor): void
    {
        $plan = $this->pending($station) ?? throw ApiException::notFound('Für diesen Sender ist keine Umstellung geplant.');
        $plan->finish(SoundSwitchPlan::STATUS_CANCELLED, sprintf('Abgebrochen von %s.', $actor->name()), null, $this->clock->now());
        $this->audit->record($actor, 'sound.switch_cancelled', 'station', $station->slug(), ['mode' => $plan->mode()]);
        $this->em->flush();
    }

    /** @return array{at: \DateTimeImmutable, expected_listeners: float, basis: string, days: int}|null */
    public function suggestion(Station $station, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        return $this->quietest->suggest($station, $from, $to);
    }

    /**
     * Prüft offene Pläne und führt fällige aus. „Niemand hört zu“ zählt nur bei frischen Live-Daten.
     *
     * @return int Zahl der abgeschlossenen Pläne
     */
    public function run(): int
    {
        $now = $this->clock->now();
        $idle = $this->settings->int('planning.idle_seconds');
        $finished = 0;
        /** @var list<SoundSwitchPlan> $plans */
        $plans = $this->em->getRepository(SoundSwitchPlan::class)->findBy(['status' => SoundSwitchPlan::STATUS_PENDING]);
        foreach ($plans as $plan) {
            $station = $plan->station();
            $listeners = $this->listeners->freshListeners($station->slug(), $now);
            if ($station->isSoundEnabled() === $plan->targetEnabled()) {
                $plan->finish(SoundSwitchPlan::STATUS_DONE, 'Der Zielzustand war schon erreicht.', $listeners, $now);
                ++$finished;
                continue;
            }
            if ($listeners === 0) {
                if ($plan->zeroSince() === null) {
                    $plan->markZero($now);
                }
            } else {
                // Hörer da oder Live-Daten veraltet: Die Zeit ohne Hörer beginnt von vorn.
                $plan->markZero(null);
            }
            $nobody = $plan->zeroSince() !== null && $now->getTimestamp() - $plan->zeroSince()->getTimestamp() >= $idle;
            $windowOpen = $plan->windowStart() === null || $now >= $plan->windowStart();

            $reason = match ($plan->mode()) {
                SoundSwitchPlan::MODE_AT => $now >= $plan->runAt() ? 'Geplante Uhrzeit erreicht.' : null,
                SoundSwitchPlan::MODE_QUIETEST => match (true) {
                    $now >= $plan->runAt() => 'Ruhigste Zeit laut Hörerverlauf erreicht.',
                    $plan->earlyWhenEmpty() && $windowOpen && $nobody => 'Früher umgestellt: Niemand hört zu.',
                    default => null,
                },
                SoundSwitchPlan::MODE_NO_LISTENERS => match (true) {
                    $windowOpen && $nobody => 'Niemand hört zu.',
                    $plan->deadline() !== null && $now >= $plan->deadline() => $plan->onDeadline() === SoundSwitchPlan::ON_DEADLINE_RUN ? 'Frist erreicht, trotz Hörern umgestellt.' : '',
                    default => null,
                },
                default => null,
            };
            if ($reason === null) {
                continue;
            }
            if ($reason === '') {
                $plan->finish(SoundSwitchPlan::STATUS_EXPIRED, 'Frist erreicht, ohne dass alle Hörer weg waren. Die Umstellung ist verworfen.', $listeners, $now);
                $this->audit->record(null, 'sound.switch_expired', 'station', $station->slug(), []);
                ++$finished;
                continue;
            }
            $notice = $this->switchNow($station, $plan->targetEnabled(), null, $reason);
            $plan->finish(SoundSwitchPlan::STATUS_DONE, $reason.($notice !== null ? ' '.$notice : ''), $listeners, $now);
            $this->logger->notice('Klangbearbeitung für {station} {state}: {reason}', ['station' => $station->slug(), 'state' => $plan->targetEnabled() ? 'eingeschaltet' : 'ausgeschaltet', 'reason' => $reason]);
            ++$finished;
        }
        $this->em->flush();

        return $finished;
    }
}
