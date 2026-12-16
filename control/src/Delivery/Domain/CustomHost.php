<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Eigene Domain eines Senders, zum Beispiel listen.sender.de. Zertifikat über HTTP-01.
 */
#[ORM\Entity]
#[ORM\Table(name: 'custom_hosts')]
#[ORM\UniqueConstraint(name: 'custom_hosts_host_key', columns: ['host'])]
class CustomHost
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dnsCheckedAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $dnsOk = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $dnsMessage = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 253)]
        private string $host,
    ) {
        $this->id = Uuid::v7();
        $this->host = mb_strtolower(rtrim($host, '.'));
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function recordDnsCheck(bool $ok, string $message, \DateTimeImmutable $at): void
    {
        $this->dnsOk = $ok;
        $this->dnsMessage = mb_substr($message, 0, 500);
        $this->dnsCheckedAt = $at;
    }

    public function dnsOk(): ?bool
    {
        return $this->dnsOk;
    }

    public function dnsCheckedAt(): ?\DateTimeImmutable
    {
        return $this->dnsCheckedAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'host' => $this->host,
            'dns_ok' => $this->dnsOk,
            'dns_message' => $this->dnsMessage,
            'dns_checked_at' => $this->dnsCheckedAt?->format(\DATE_ATOM),
        ];
    }
}
