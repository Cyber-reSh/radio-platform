<?php

declare(strict_types=1);

namespace App\Edges\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stand der Edge-Server als Ganzes, eine Zeile: der letzte Bericht von eas (Gruppen und Störungen) und das letzte
 * Schreiben der Knotengruppen nach Consul.
 */
#[ORM\Entity]
#[ORM\Table(name: 'edge_status')]
class EdgeStatus
{
    public const ID = 1;

    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    private int $id = self::ID;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reportReceivedAt = null;

    /** Zeit des Berichts auf der Uhr von eas, in Sekunden seit 1970. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $reportSentAt = null;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $reportGroups = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $reportProblems = [];

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $kvWrittenAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $kvError = null;

    public function reportReceivedAt(): ?\DateTimeImmutable
    {
        return $this->reportReceivedAt;
    }

    public function reportSentAt(): ?int
    {
        return $this->reportSentAt;
    }

    /** @return list<array<string, mixed>> */
    public function reportGroups(): array
    {
        return $this->reportGroups;
    }

    /** @return list<string> */
    public function reportProblems(): array
    {
        return $this->reportProblems;
    }

    public function kvWrittenAt(): ?\DateTimeImmutable
    {
        return $this->kvWrittenAt;
    }

    public function kvError(): ?string
    {
        return $this->kvError;
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @param list<string>               $problems
     */
    public function recordReport(int $sentAt, array $groups, array $problems, \DateTimeImmutable $now): void
    {
        $this->reportSentAt = $sentAt;
        $this->reportGroups = $groups;
        $this->reportProblems = $problems;
        $this->reportReceivedAt = $now;
    }

    public function recordKv(?string $error, \DateTimeImmutable $now): void
    {
        $this->kvError = $error;
        if ($error === null) {
            $this->kvWrittenAt = $now;
        }
    }
}
