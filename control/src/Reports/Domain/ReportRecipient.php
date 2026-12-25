<?php

declare(strict_types=1);

namespace App\Reports\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Empfänger der monatlichen Mediadaten. Wer sich abmeldet, bleibt eingetragen: Sonst könnte der Sender die Adresse
 * versehentlich wieder aufnehmen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'report_recipients')]
#[ORM\UniqueConstraint(name: 'report_recipients_unique', columns: ['station_id', 'email'])]
class ReportRecipient
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** Steht in jeder Mail an diese Adresse und erlaubt nur das Ab- und Anmelden; deshalb im Klartext. */
    #[ORM\Column(length: 64, unique: true)]
    private string $token;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $unsubscribedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\Column(length: 180)]
        private string $createdBy,
        /** Seit wann die Adresse Mails bekommt; nach einer Abmeldung zählt die neue Anmeldung. */
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $subscribedAt,
    ) {
        $this->id = Uuid::v7();
        $this->token = bin2hex(random_bytes(32));
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function email(): string
    {
        return $this->email;
    }

    public function createdBy(): string
    {
        return $this->createdBy;
    }

    public function token(): string
    {
        return $this->token;
    }

    public function subscribedAt(): \DateTimeImmutable
    {
        return $this->subscribedAt;
    }

    public function unsubscribedAt(): ?\DateTimeImmutable
    {
        return $this->unsubscribedAt;
    }

    public function isSubscribed(): bool
    {
        return $this->unsubscribedAt === null;
    }

    public function unsubscribe(\DateTimeImmutable $now): void
    {
        $this->unsubscribedAt ??= $now;
    }

    public function resubscribe(\DateTimeImmutable $now): void
    {
        if ($this->unsubscribedAt !== null) {
            $this->unsubscribedAt = null;
            $this->subscribedAt = $now;
        }
    }
}
