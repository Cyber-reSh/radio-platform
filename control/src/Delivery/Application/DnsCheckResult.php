<?php

declare(strict_types=1);

namespace App\Delivery\Application;

final readonly class DnsCheckResult
{
    /**
     * @param list<string> $cnames
     * @param list<string> $addresses
     */
    public function __construct(
        public bool $ok,
        public string $message,
        public array $cnames,
        public array $addresses,
        /** Die Prüfung kam zu keinem Ergebnis, etwa weil DNS nicht antwortet. Der bisherige Stand gilt dann weiter. */
        public bool $undetermined = false,
    ) {
    }

    public static function undetermined(string $message): self
    {
        return new self(false, $message, [], [], true);
    }

    /** Der Eintrag fehlt oder zeigt woandershin. */
    public function missing(): bool
    {
        return !$this->ok && !$this->undetermined;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['ok' => $this->ok, 'message' => $this->message, 'cnames' => $this->cnames, 'addresses' => $this->addresses];
    }
}
