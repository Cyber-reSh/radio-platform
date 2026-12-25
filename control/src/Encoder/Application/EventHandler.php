<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Alerts\Application\SourceDownCheck;
use App\Alerts\Infrastructure\CheckSilenceMessage;
use App\Alerts\Infrastructure\CheckSourceDownMessage;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Player\Application\CoverRequests;
use App\Shared\Application\ApiException;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use App\Stations\Domain\Station;
use App\Video\Application\VideoState;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Verarbeitet Meldungen des Encoders: Verbindungen von Zuspielung und Reservequelle, Stille, abgelehnte Anmeldungen,
 * Titel, Wechsel auf Sendung und ob an der Annahme von Video Bild ankommt.
 */
final readonly class EventHandler
{
    /** Höchstzahl gespeicherter Zusatzfelder je Titel und deren Länge. Liquidsoap liefert viele interne Felder mit. */
    private const EXTRA_MAX_FIELDS = 40;
    private const VALUE_MAX_LENGTH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
        private SettingsRegistry $settings,
        private SourceDownCheck $alerts,
        private SourceState $source,
        private CoverRequests $covers,
        private VideoState $video,
    ) {
    }

    /** @param array<mixed> $data Objekt oder Liste von Paaren [Schlüssel, Wert], wie Liquidsoap sie schickt */
    public function handle(string $stationSlug, string $type, \DateTimeImmutable $at, array $data): void
    {
        if (!\in_array($type, SourceEvent::TYPES, true)) {
            throw ApiException::invalid(sprintf('Die Meldung „%s“ kennt die Steuerung nicht. Erlaubt sind: %s.', $type, implode(', ', SourceEvent::TYPES)));
        }
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => $stationSlug]);
        if (!$station instanceof Station) {
            throw ApiException::notFound(sprintf('Den Sender „%s“ gibt es nicht mehr. Der Encoder holt beim nächsten Abgleich die aktuellen Skripte.', $stationSlug));
        }
        $fields = self::fields($data);
        if ($type === SourceEvent::ON_AIR && !\in_array($fields['source'] ?? null, SourceState::ON_AIR, true)) {
            throw ApiException::invalid('Die Meldung „on_air“ nennt in „source“, was auf Sendung ist: „main“, „reserve“ oder „fallback“.');
        }
        if ($this->isRepeated($station, $type, $at, $fields)) {
            return;
        }
        if (\in_array($type, [SourceEvent::VIDEO_CONNECTED, SourceEvent::VIDEO_DISCONNECTED], true) && !$this->video->apply($station, $type, $at, $fields)) {
            return;
        }
        $event = new SourceEvent($station, $type, $at, \in_array($type, [SourceEvent::CONNECTED, SourceEvent::RESERVE_CONNECTED], true) ? ['headers' => $fields] : $fields);
        $this->em->persist($event);

        match ($type) {
            SourceEvent::METADATA => $this->trackChanged($station, $at, $fields),
            SourceEvent::DISCONNECTED => $this->sourceDisconnected($station, $at),
            SourceEvent::CONNECTED => $this->sourceConnected($station, $fields),
            SourceEvent::SILENCE_STARTED => $this->silenceStarted($station, $event),
            SourceEvent::ON_AIR => $this->onAirChanged($station, $at, $fields),
            default => null,
        };
        $this->em->flush();
        if ($type === SourceEvent::CONNECTED) {
            $this->alerts->recovered($station, $at);
        }
        if ($type === SourceEvent::REJECTED) {
            $this->alerts->rejectedLogins($station, $at);
        }
        if ($type === SourceEvent::SILENCE_ENDED) {
            $this->alerts->soundReturned($station, $at);
        }
    }

    /**
     * Verbinden, Trennen, Stille und Wechsel auf Sendung schickt der Encoder erneut, wenn er keine Antwort bekam. Hatte die
     * Steuerung die Meldung schon angenommen, steht sie dann als letzte ihrer Art da und zählt kein zweites Mal.
     *
     * @param array<string, string> $fields
     */
    private function isRepeated(Station $station, string $type, \DateTimeImmutable $at, array $fields): bool
    {
        $last = match ($type) {
            SourceEvent::CONNECTED, SourceEvent::DISCONNECTED => $this->source->lastConnection($station),
            SourceEvent::SILENCE_STARTED, SourceEvent::SILENCE_ENDED => $this->source->lastSoundReport($station),
            SourceEvent::RESERVE_CONNECTED, SourceEvent::RESERVE_DISCONNECTED => $this->source->lastReserveConnection($station),
            SourceEvent::RESERVE_SILENCE_STARTED, SourceEvent::RESERVE_SILENCE_ENDED => $this->source->lastReserveSoundReport($station),
            SourceEvent::ON_AIR => $this->source->lastChange($station),
            default => null,
        };

        return $last?->type() === $type && $last->occurredAt()->getTimestamp() === $at->getTimestamp()
            && ($type !== SourceEvent::ON_AIR || ($last->data()['source'] ?? null) === $fields['source']);
    }

    /**
     * Sekunden bis zur Prüfung, ob ein Zustand `$after` Sekunden nach `$at` noch besteht. Kommt die Meldung erst nach einem
     * Ausfall der Steuerung an, bleibt mindestens ein Versuch des Encoders Zeit, damit auch die Meldungen dahinter da sind.
     */
    private function secondsUntilCheck(\DateTimeImmutable $at, int $after): int
    {
        $age = max(0, $this->clock->now()->getTimestamp() - $at->getTimestamp());
        $retry = $this->settings->int('encoder.events_retry_seconds');

        return max($age >= $retry ? $retry : 0, $after - $age);
    }

    /** Beendet den laufenden Titel und prüft nach `alerts.source_down_after_seconds`, ob die Quelle getrennt blieb. */
    private function sourceDisconnected(Station $station, \DateTimeImmutable $at): void
    {
        // Läuft schon die Reservequelle, gehört der laufende Titel ihr.
        if ($this->source->onAir($station) !== SourceState::RESERVE) {
            $this->endPlay($station, $at);
        }
        $delay = $this->secondsUntilCheck($at, $this->settings->int('alerts.source_down_after_seconds')) * 1000;
        $this->bus->dispatch(new CheckSourceDownMessage($station->id()->toRfc4122(), $at->format(\DATE_ATOM)), [new DelayStamp($delay)]);
    }

    /**
     * Mit dem Wechsel kommt der Titel der neuen Quelle; ohne Titel endet der bisherige.
     *
     * @param array<string, string> $fields
     */
    private function onAirChanged(Station $station, \DateTimeImmutable $at, array $fields): void
    {
        unset($fields['source']);
        if (self::clean($fields['title'] ?? '') === '') {
            $this->endPlay($station, $at);

            return;
        }
        $this->trackChanged($station, $at, $fields);
    }

    private function endPlay(Station $station, \DateTimeImmutable $at): void
    {
        $play = $this->openPlay($station);
        if ($play !== null && $play->startedAt() <= $at) {
            $play->end($at);
        }
    }

    /** Prüft nach `alerts.silence_after_seconds`, ob es still blieb. Die Zeit, die der Encoder schon gemessen hat, zählt mit. */
    private function silenceStarted(Station $station, SourceEvent $event): void
    {
        $after = $this->settings->int('alerts.silence_after_seconds');
        if ($after === 0) {
            return;
        }
        $delay = $this->secondsUntilCheck($event->occurredAt(), $after - $event->measuredSeconds()) * 1000;
        $this->bus->dispatch(new CheckSilenceMessage($station->id()->toRfc4122(), $event->occurredAt()->format(\DATE_ATOM)), [new DelayStamp($delay)]);
    }

    /** @param array<string, string> $fields */
    private function trackChanged(Station $station, \DateTimeImmutable $at, array $fields): void
    {
        $artist = self::clean($fields['artist'] ?? '');
        $title = self::clean($fields['title'] ?? '');
        if ($artist !== '' && $title !== '') {
            $raw = $artist.' - '.$title;
        } elseif ($title !== '') {
            $raw = $title;
            $parts = explode(' - ', $title, 2);
            [$artist, $title] = \count($parts) === 2 ? [trim($parts[0]), trim($parts[1])] : ['', $title];
        } else {
            return;
        }

        $open = $this->openPlay($station);
        if ($open !== null && $open->rawTitle() === $raw) {
            return;
        }
        $open?->end($at);

        $extra = [];
        foreach ($fields as $key => $value) {
            if ($key === 'artist' || $key === 'title' || \count($extra) >= self::EXTRA_MAX_FIELDS) {
                continue;
            }
            $extra[$key] = self::clean($value);
        }
        $play = new TrackPlay($station, $at, $raw, $artist !== '' ? $artist : null, $title !== '' ? $title : null, $extra);
        $this->em->persist($play);
        $this->covers->titleStarted($play);
    }

    /** @param array<string, string> $headers */
    private function sourceConnected(Station $station, array $headers): void
    {
        $detected = SourceFormat::fromHeaders($headers);
        if ($detected === null) {
            return;
        }
        $mismatch = $detected->differsFrom($station->sourceCodec(), $station->sourceBitrate());
        $wasMismatch = $station->sourceFormatMismatch();
        $station->recordDetectedFormat($detected->label(), $mismatch);
        if ($mismatch !== $wasMismatch) {
            // Das Skript hängt an der Abweichung: Der Zeitstempel zeigt dem Encoder die Änderung an.
            $station->touch($this->clock->now());
            $this->audit->record(null, $mismatch ? 'station.source_format_mismatch' : 'station.source_format_matches', 'station', $station->slug(), [
                'declared' => trim($station->sourceCodec().' '.($station->sourceBitrate() ?? '')),
                'detected' => $detected->label(),
            ]);
        }
    }

    private function openPlay(Station $station): ?TrackPlay
    {
        return $this->em->getRepository(TrackPlay::class)->findOneBy(['station' => $station, 'endedAt' => null], ['startedAt' => 'DESC']);
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, string>
     */
    private static function fields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            if (\is_array($value) && array_is_list($value) && \count($value) === 2 && \is_string($value[0])) {
                [$key, $value] = $value;
            }
            if (!\is_string($key) || !\is_scalar($value)) {
                continue;
            }
            $fields[strtolower($key)] = mb_substr((string) $value, 0, self::VALUE_MAX_LENGTH);
        }

        return $fields;
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $value));
    }
}
