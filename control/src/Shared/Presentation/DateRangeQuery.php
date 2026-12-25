<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Shared\Application\ApiException;
use App\Shared\Application\DateRange;
use Symfony\Component\HttpFoundation\Request;

/** Liest einen Zeitraum aus den Abfrageparametern `from` und `to`: Tage in Ortszeit, `to` einschließlich. Ohne Angabe der laufende Monat. */
final class DateRangeQuery
{
    /** @param string $setting Einstellung, aus der $maxDays kommt; die Meldung nennt sie */
    public static function read(Request $request, \DateTimeImmutable $now, int $maxDays, string $setting): DateRange
    {
        $today = $now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
        $from = self::date($request->query->getString('from'), 'from') ?? $today->modify('first day of this month');
        $to = self::date($request->query->getString('to'), 'to') ?? $today;
        if ($to < $from) {
            throw ApiException::invalid('Das Ende des Zeitraums liegt vor seinem Beginn. Tausch „von“ und „bis“.', ['to' => 'Muss am oder nach dem Beginn liegen.']);
        }
        $days = (int) $from->diff($to)->days + 1;
        if ($days > $maxDays) {
            throw ApiException::invalid(\sprintf('Der Zeitraum umfasst %d Tage, erlaubt sind höchstens %d (Einstellung „%s“). Wähle einen kürzeren Zeitraum.', $days, $maxDays, $setting), ['from' => 'Zeitraum zu lang.']);
        }

        return new DateRange($from, $to->modify('+1 day'));
    }

    private static function date(string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone(date_default_timezone_get()));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiges Datum. Gib das Datum als JJJJ-MM-TT an, etwa 2026-12-01.', $value), [$field => 'Datum als JJJJ-MM-TT.']);
        }

        return $date;
    }
}
