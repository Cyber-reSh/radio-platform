<?php

declare(strict_types=1);

namespace App\Stats\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Eingefrorene Kennzahlen eines Senders für einen abgeschlossenen Monat („JJJJ-MM“) mit dem Regelstand, nach dem sie
 * gerechnet wurden. Berichte und Freigaben zeigen nur Fassungen. Eine neue Fassung ersetzt die alte, die alte bleibt
 * abrufbar.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stats_report_versions')]
#[ORM\UniqueConstraint(name: 'stats_report_versions_unique', columns: ['station_id', 'period', 'version'])]
class ReportVersion
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $supersededBy = null;

    /**
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $figures
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 7)]
        private string $period,
        #[ORM\Column(type: Types::INTEGER)]
        private int $version,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $rules,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $figures,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        /** E-Mail des Kontos; null beim automatischen Abschluss. */
        #[ORM\Column(length: 180, nullable: true)]
        private ?string $createdBy = null,
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $reason = null,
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

    public function version(): int
    {
        return $this->version;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->rules;
    }

    /** @return array<string, mixed> */
    public function figures(): array
    {
        return $this->figures;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isSuperseded(): bool
    {
        return $this->supersededBy !== null;
    }

    public function supersede(self $next): void
    {
        $this->supersededBy = $next->id;
    }

    /** @return array<string, mixed> ohne die Kennzahlen selbst */
    public function summary(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'period' => $this->period,
            'version' => $this->version,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'created_by' => $this->createdBy,
            'reason' => $this->reason,
            'current' => $this->supersededBy === null,
            'rules' => $this->rules,
        ];
    }
}
