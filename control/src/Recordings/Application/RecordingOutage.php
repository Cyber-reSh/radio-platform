<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Ein eingeschalteter Mitschnitt, der länger steht als erlaubt. */
final readonly class RecordingOutage
{
    public function __construct(
        public string $station,
        public string $message,
        /** Ende des letzten Tons im Mitschnitt; null, wenn es noch keinen gibt. */
        public ?\DateTimeImmutable $lastSoundAt,
        /** Ab hier zählt der Ausfall als zu lang. */
        public \DateTimeImmutable $overdueSince,
    ) {
    }
}
