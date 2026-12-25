<?php

declare(strict_types=1);

namespace App\Recordings\Domain;

/** Belegter Speicher eines Senders und wie weit sein Mitschnitt zurückreicht. */
final readonly class RecordingUsage
{
    public function __construct(public int $bytes, public ?int $oldestMs)
    {
    }
}
