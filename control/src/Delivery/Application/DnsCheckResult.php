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
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['ok' => $this->ok, 'message' => $this->message, 'cnames' => $this->cnames, 'addresses' => $this->addresses];
    }
}
