<?php

declare(strict_types=1);

namespace App\Video\Application;

/** Antwort auf eine Anmeldung an der Annahme: angenommen oder abgelehnt mit Status, Kennung und Grund. */
final readonly class IngestDecision
{
    private function __construct(public int $status, public ?string $code, public ?string $message)
    {
    }

    public static function accepted(): self
    {
        return new self(200, null, null);
    }

    public static function denied(int $status, string $code, string $message): self
    {
        return new self($status, $code, $message);
    }

    public function isAccepted(): bool
    {
        return $this->code === null;
    }
}
