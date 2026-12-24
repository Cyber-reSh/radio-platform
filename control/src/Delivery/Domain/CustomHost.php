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
    public const TLS_HTTP = 'http';
    public const TLS_DNS_ALIAS = 'dns-alias';
    public const TLS_METHODS = [self::TLS_HTTP, self::TLS_DNS_ALIAS];
    /** Prüfungen, die eine Domain bestanden haben muss, bevor sie Player und Streams ausliefert; auch als Suchbedingung. */
    public const READY = ['ownershipOk' => true, 'dnsOk' => true, 'tlsOk' => true];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dnsCheckedAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $dnsOk = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $dnsMessage = null;

    /** So viele regelmäßige Prüfungen in Folge fehlte ein Eintrag, während die Domain am Netz war. */
    #[ORM\Column(options: ['default' => 0])]
    private int $dnsMisses = 0;

    /** Weg zum Zertifikat: http (HTTP-01, Port 80) oder dns-alias (DNS-01 über CNAME von _acme-challenge). */
    #[ORM\Column(length: 10, options: ['default' => 'http'])]
    private string $tlsMethod = self::TLS_HTTP;

    #[ORM\Column(nullable: true)]
    private ?bool $tlsOk = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $tlsMessage = null;

    /** Zufälliger Wert für den TXT-Eintrag, mit dem der Sender den Besitz der Domain belegt. */
    #[ORM\Column(length: 64, options: ['default' => ''])]
    private string $verificationToken;

    #[ORM\Column(nullable: true)]
    private ?bool $ownershipOk = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $ownershipMessage = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 253)]
        private string $host,
    ) {
        $this->id = Uuid::v7();
        $this->host = mb_strtolower(rtrim($host, '.'));
        $this->verificationToken = bin2hex(random_bytes(16));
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

    /** Die Prüfung ändert am Stand nichts, hinterlässt aber ihren Hinweis. */
    public function keepDnsState(string $message, \DateTimeImmutable $at): void
    {
        $this->dnsMessage = mb_substr($message, 0, 500);
        $this->dnsCheckedAt = $at;
    }

    public function keepTlsState(?string $message): void
    {
        if ($message !== null) {
            $this->tlsMessage = mb_substr($message, 0, 500);
        }
    }

    public function keepOwnershipState(string $message): void
    {
        $this->ownershipMessage = mb_substr($message, 0, 500);
    }

    public function countDnsMiss(): void
    {
        ++$this->dnsMisses;
    }

    public function clearDnsMisses(): void
    {
        $this->dnsMisses = 0;
    }

    public function dnsMisses(): int
    {
        return $this->dnsMisses;
    }

    public function dnsMessage(): ?string
    {
        return $this->dnsMessage;
    }

    public function tlsMessage(): ?string
    {
        return $this->tlsMessage;
    }

    public function setTlsMethod(string $method): void
    {
        if (!\in_array($method, self::TLS_METHODS, true)) {
            throw new \InvalidArgumentException(\sprintf('Unbekannter Weg zum Zertifikat: %s', $method));
        }
        $this->tlsMethod = $method;
        $this->tlsOk = null;
        $this->tlsMessage = null;
    }

    public function tlsMethod(): string
    {
        return $this->tlsMethod;
    }

    public function recordTlsCheck(bool $ok, string $message): void
    {
        $this->tlsOk = $ok;
        $this->tlsMessage = mb_substr($message, 0, 500);
    }

    public function tlsOk(): ?bool
    {
        return $this->tlsOk;
    }

    public function verificationToken(): string
    {
        return $this->verificationToken;
    }

    public function recordOwnershipCheck(bool $ok, string $message): void
    {
        $this->ownershipOk = $ok;
        $this->ownershipMessage = mb_substr($message, 0, 500);
    }

    /** Hat der Sender den Besitz der Domain mit dem TXT-Eintrag belegt? Vorher wird sie nicht geroutet. */
    public function ownershipOk(): ?bool
    {
        return $this->ownershipOk;
    }

    /** Bereit für Traefik: Besitz belegt, zeigt auf die Plattform, und der gewählte Weg zum Zertifikat ist eingerichtet. */
    public function isReady(): bool
    {
        foreach (self::READY as $check => $passed) {
            if ($this->{$check} !== $passed) {
                return false;
            }
        }

        return true;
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
            'dns_misses' => $this->dnsMisses,
            'dns_checked_at' => $this->dnsCheckedAt?->format(\DATE_ATOM),
            'tls_method' => $this->tlsMethod,
            'tls_ok' => $this->tlsOk,
            'tls_message' => $this->tlsMessage,
            'ownership_ok' => $this->ownershipOk,
            'ownership_message' => $this->ownershipMessage,
            'ready' => $this->isReady(),
        ];
    }
}
