<?php

declare(strict_types=1);

namespace App\Shared\Application;

/** Ganze Tage in Ortszeit. */
final readonly class DateRange
{
    /** @param \DateTimeImmutable $to Mitternacht nach dem letzten Tag */
    public function __construct(public \DateTimeImmutable $from, public \DateTimeImmutable $to)
    {
    }

    public function lastDay(): \DateTimeImmutable
    {
        return $this->to->modify('-1 day');
    }
}
