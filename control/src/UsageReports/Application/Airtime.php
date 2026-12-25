<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

use App\Encoder\Domain\SourceEvent;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Wann ein Sender sein Programm ausgestrahlt hat: Die Zuspielung oder die Reservequelle ist verbunden und liefert Ton.
 * Grundlage sind die Meldungen des Encoders. Vor ihrer Aufbewahrungsfrist ist der Stand unbekannt.
 */
final readonly class Airtime
{
    public const ON_AIR = 'no_title';
    public const OFF_AIR = 'no_source';
    public const UNKNOWN = 'unknown';

    public function __construct(private Connection $db, private SettingsRegistry $settings, private ClockInterface $clock)
    {
    }

    /** @return list<array{from: int, to: int, state: string}> lückenlos über den Zeitraum, höchstens bis jetzt */
    public function segments(Station $station, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $now = $this->clock->now();
        $start = $from->getTimestamp();
        $end = min($to->getTimestamp(), $now->getTimestamp());
        if ($end <= $start) {
            return [];
        }
        $since = $now->modify(\sprintf('-%d days', $this->settings->int('retention.source_state_days')))->getTimestamp();
        $known = min($end, max($start, $since));
        $segments = [];
        self::append($segments, $start, $known, self::UNKNOWN);

        $events = $this->events($station, $known, $end);
        $active = $this->initial($station, $known, $events);
        $cursor = $known;
        foreach ($events as [$at, $type]) {
            self::append($segments, $cursor, $at, self::state($active));
            $active[$type] = true;
            $active[self::OPPOSITE[$type]] = false;
            $cursor = $at;
        }
        self::append($segments, $cursor, $end, self::state($active));

        return $segments;
    }

    /** Jede Meldung hebt ihr Gegenstück auf. */
    private const OPPOSITE = [
        SourceEvent::CONNECTED => SourceEvent::DISCONNECTED,
        SourceEvent::DISCONNECTED => SourceEvent::CONNECTED,
        SourceEvent::SILENCE_STARTED => SourceEvent::SILENCE_ENDED,
        SourceEvent::SILENCE_ENDED => SourceEvent::SILENCE_STARTED,
        SourceEvent::RESERVE_CONNECTED => SourceEvent::RESERVE_DISCONNECTED,
        SourceEvent::RESERVE_DISCONNECTED => SourceEvent::RESERVE_CONNECTED,
        SourceEvent::RESERVE_SILENCE_STARTED => SourceEvent::RESERVE_SILENCE_ENDED,
        SourceEvent::RESERVE_SILENCE_ENDED => SourceEvent::RESERVE_SILENCE_STARTED,
    ];

    /** @return list<array{int, string}> */
    private function events(Station $station, int $from, int $to): array
    {
        return array_map(static fn (array $row): array => [(int) $row['at'], (string) $row['type']], $this->db->fetchAllAssociative(
            'SELECT floor(extract(epoch FROM occurred_at))::bigint AS at, type FROM source_events
              WHERE station_id = ? AND type IN (?) AND occurred_at > to_timestamp(?) AND occurred_at < to_timestamp(?) ORDER BY occurred_at, id',
            [$station->id()->toRfc4122(), SourceEvent::STATE_TYPES, $from, $to],
            [1 => ArrayParameterType::STRING],
        ));
    }

    /**
     * Stand am Anfang: die jeweils letzte Meldung davor. Fehlt sie, folgt der Stand aus der nächsten Meldung: Wer sich
     * trennt, war vorher verbunden.
     *
     * @param list<array{int, string}> $events
     *
     * @return array<string, bool>
     */
    private function initial(Station $station, int $at, array $events): array
    {
        $before = $this->db->fetchAllKeyValue(
            'SELECT type, max(extract(epoch FROM occurred_at)) FROM source_events WHERE station_id = ? AND type IN (?) AND occurred_at <= to_timestamp(?) GROUP BY type',
            [$station->id()->toRfc4122(), SourceEvent::STATE_TYPES, $at],
            [1 => ArrayParameterType::STRING],
        );
        $active = [];
        foreach (self::OPPOSITE as $type => $opposite) {
            if (isset($before[$type]) || isset($before[$opposite])) {
                $active[$type] = (float) ($before[$type] ?? 0) > (float) ($before[$opposite] ?? 0);
                continue;
            }
            $next = array_values(array_filter($events, static fn (array $event): bool => $event[1] === $type || $event[1] === $opposite))[0][1] ?? null;
            $active[$type] = $next === $opposite;
        }

        return $active;
    }

    /** @param array<string, bool> $active */
    private static function state(array $active): string
    {
        $main = $active[SourceEvent::CONNECTED] && !$active[SourceEvent::SILENCE_STARTED];
        $reserve = $active[SourceEvent::RESERVE_CONNECTED] && !$active[SourceEvent::RESERVE_SILENCE_STARTED];

        return $main || $reserve ? self::ON_AIR : self::OFF_AIR;
    }

    /** @param list<array{from: int, to: int, state: string}> $segments */
    private static function append(array &$segments, int $from, int $to, string $state): void
    {
        if ($to <= $from) {
            return;
        }
        $last = array_key_last($segments);
        if ($last !== null && $segments[$last]['state'] === $state) {
            $segments[$last]['to'] = $to;

            return;
        }
        $segments[] = ['from' => $from, 'to' => $to, 'state' => $state];
    }
}
