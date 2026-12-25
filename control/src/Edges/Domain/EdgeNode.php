<?php

declare(strict_types=1);

namespace App\Edges\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Edge-Server, wie eas ihn zuletzt gemeldet hat, und seine Zugangsdaten als Prüfsumme. Die Zugangsdaten selbst
 * verlassen control nur einmal, in der Antwort an eas.
 */
#[ORM\Entity]
#[ORM\Table(name: 'edge_nodes')]
#[ORM\UniqueConstraint(name: 'edge_nodes_hostname_key', columns: ['hostname'])]
#[ORM\Index(name: 'edge_nodes_token_idx', columns: ['token_hash'])]
class EdgeNode
{
    /** Zustände, die eas meldet. */
    public const STATES = ['provisioning', 'ready', 'active', 'draining', 'deprovisioning', 'deprovisioned'];
    public const HOSTNAME_PATTERN = '~^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$~';
    public const MESSAGE_MAX_LENGTH = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20)]
    private string $state = 'provisioning';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $stateSince = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $addresses = [];

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $txBps = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $rxBps = null;

    #[ORM\Column(nullable: true)]
    private ?int $listeners = null;

    /** @var array<string, int>|null Hörer je Mount; null ohne aktuelle Messung */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $mountListeners = null;

    #[ORM\Column(length: self::MESSAGE_MAX_LENGTH, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tokenHash = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $relayPasswordHash = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $credentialsIssuedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $credentialsRevokedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastReportedAt = null;

    public function __construct(
        #[ORM\Column(length: 63)]
        private string $hostname,
        #[ORM\Column(length: 32)]
        private string $nodeGroup,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function hostname(): string
    {
        return $this->hostname;
    }

    public function hasCredentials(): bool
    {
        return $this->tokenHash !== null;
    }

    public function lastReportedAt(): ?\DateTimeImmutable
    {
        return $this->lastReportedAt;
    }

    /** Neue Zugangsdaten ersetzen die bisherigen. */
    public function issueCredentials(string $group, string $tokenHash, string $relayPasswordHash, \DateTimeImmutable $now): void
    {
        $this->nodeGroup = $group;
        $this->tokenHash = $tokenHash;
        $this->relayPasswordHash = $relayPasswordHash;
        $this->credentialsIssuedAt = $now;
        $this->credentialsRevokedAt = null;
    }

    public function revokeCredentials(\DateTimeImmutable $now): bool
    {
        if ($this->tokenHash === null) {
            return false;
        }
        $this->tokenHash = null;
        $this->relayPasswordHash = null;
        $this->credentialsRevokedAt = $now;

        return true;
    }

    /**
     * @param list<string>            $addresses
     * @param array<string, int>|null $mountListeners
     */
    public function report(string $group, string $state, ?\DateTimeImmutable $since, array $addresses, ?int $txBps, ?int $rxBps, ?int $listeners, ?array $mountListeners, ?string $message, \DateTimeImmutable $now): void
    {
        $this->nodeGroup = $group;
        $this->state = $state;
        $this->stateSince = $since;
        $this->addresses = $addresses;
        $this->txBps = $txBps;
        $this->rxBps = $rxBps;
        $this->listeners = $listeners;
        $this->mountListeners = $mountListeners;
        $this->message = $message;
        $this->lastReportedAt = $now;
    }

    /**
     * @param \DateTimeImmutable|null $latestReport Zeitpunkt des letzten Berichts von eas
     *
     * @return array<string, mixed> Für die Oberfläche, ohne Zugangsdaten und ohne deren Prüfsummen.
     */
    public function toArray(?\DateTimeImmutable $latestReport): array
    {
        return [
            'hostname' => $this->hostname,
            'group' => $this->nodeGroup,
            'state' => $this->state,
            'since' => $this->stateSince?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'addresses' => $this->addresses,
            'tx_bps' => $this->txBps,
            'rx_bps' => $this->rxBps,
            'listeners' => $this->listeners,
            'message' => $this->message,
            'reported' => $latestReport !== null && $this->lastReportedAt !== null && $this->lastReportedAt >= $latestReport,
            'credentials' => $this->tokenHash !== null ? 'valid' : ($this->credentialsRevokedAt !== null ? 'revoked' : 'none'),
        ];
    }
}
