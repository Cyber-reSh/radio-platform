<?php

declare(strict_types=1);

namespace App\Stats\Application;

/** Stand der Hörerdaten vom Zugriffsprotokoll bis zur Statistik, in Worten für Leitstand und Mail. */
final readonly class IngestReport
{
    public const STATE_OK = 'ok';
    public const STATE_WARN = 'warn';
    public const STATE_ERROR = 'error';

    /**
     * @param list<array{name: string, state: string, last_received_at: ?\DateTimeImmutable}> $nodes
     * @param int                                                                             $retryable Lieferungen, die ein neuer Versuch verarbeiten könnte
     */
    public function __construct(
        public string $state,
        public string $label,
        public string $message,
        public array $nodes,
        public int $retryable,
        public ?\DateTimeImmutable $lastReceivedAt,
    ) {
    }

    public function isSilent(): bool
    {
        return $this->state === self::STATE_ERROR;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'label' => $this->label,
            'message' => $this->message,
            'nodes' => array_map(static fn (array $n): array => ['last_received_at' => $n['last_received_at']?->format(\DATE_ATOM)] + $n, $this->nodes),
            'retryable' => $this->retryable,
        ];
    }
}
