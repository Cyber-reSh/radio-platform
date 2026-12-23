<?php

declare(strict_types=1);

namespace App\Stats\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Schlüssel für die Hörer-Schlüssel eines Zeitraums (Kalendermonat „JJJJ-MM“). Verschlüsselt gespeichert und beim
 * Abschluss des Zeitraums gelöscht: Danach lässt sich kein Hörer-Schlüssel mehr einer Adresse zuordnen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stats_listener_keys')]
class ListenerKeyPeriod
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column(length: 7, unique: true)]
        private string $period,
        /** Mit Crypto verschlüsselt; null nach dem Löschen. */
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $secret,
        \DateTimeImmutable $now,
        /** So viele Bit einer IPv6-Adresse zählen in diesem Monat; null: die ganze Adresse (Monate von vor dieser Regel). */
        #[ORM\Column(type: Types::SMALLINT, nullable: true)]
        private ?int $ipv6PrefixBits = null,
    ) {
        if (preg_match('~^\d{4}-(0[1-9]|1[0-2])$~', $period) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Der Zeitraum „%s“ hat nicht die Form JJJJ-MM.', $period));
        }
        $this->id = Uuid::v7();
        $this->createdAt = $now;
    }

    public function period(): string
    {
        return $this->period;
    }

    public function secret(): ?string
    {
        return $this->secret;
    }

    public function ipv6PrefixBits(): ?int
    {
        return $this->ipv6PrefixBits;
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function delete(\DateTimeImmutable $at): void
    {
        $this->secret = null;
        $this->deletedAt ??= $at;
    }
}
