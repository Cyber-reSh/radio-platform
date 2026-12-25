<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Rechnet zwischen den Millisekunden im Mitschnitt und der Ortszeit der Plattform. */
final class RecordingTime
{
    public static function zone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }

    public static function local(int $ms): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.intdiv($ms, 1000)))->setTimezone(self::zone())->modify(\sprintf('+%d ms', $ms % 1000));
    }

    public static function iso(int $ms): string
    {
        return self::local($ms)->format('Y-m-d\TH:i:s.vP');
    }

    public static function ms(\DateTimeInterface $time): int
    {
        return (int) $time->format('Uv');
    }
}
