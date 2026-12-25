<?php

declare(strict_types=1);

namespace App\Reports\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Link auf die Mediadaten eines Monats für Werbekunden ohne Konto. Gespeichert ist nur der Hash des Tokens; der Link
 * zeigt immer die aktuelle Fassung des Monats und läuft zum angegebenen Zeitpunkt ab.
 */
#[ORM\Entity]
#[ORM\Table(name: 'report_shares')]
#[ORM\Index(name: 'report_shares_station_idx', columns: ['station_id', 'period'])]
class ReportShare
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 7)]
        private string $period,
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        #[ORM\Column(length: 180)]
        private string $createdBy,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $label = null,
        /** Der Link steht in einer Monatsmail; `label` nennt dann den Empfänger. */
        #[ORM\Column(options: ['default' => false])]
        private bool $byMail = false,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function period(): string
    {
        return $this->period;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        $this->revokedAt ??= $now;
    }

    /** @return array<string, string|bool|null> */
    public function toArray(\DateTimeImmutable $now): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'period' => $this->period,
            'label' => $this->label,
            'by_mail' => $this->byMail,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'expires_at' => $this->expiresAt->format(\DATE_ATOM),
            'revoked_at' => $this->revokedAt?->format(\DATE_ATOM),
            'active' => !$this->isRevoked() && !$this->isExpired($now),
        ];
    }
}
