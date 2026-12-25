<?php

declare(strict_types=1);

namespace App\Reports\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** Monatlicher Versand der Mediadaten eines Senders: ob er läuft und an welchem Tag. */
#[ORM\Entity]
#[ORM\Table(name: 'report_mail_plans')]
class ReportMailPlan
{
    /** Den 29. bis 31. gibt es nicht in jedem Monat. */
    public const LAST_SEND_DAY = 28;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** Seit wann der Versand läuft; null heißt abgeschaltet. Termine davor holt die Plattform nicht nach. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $activeSince = null;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $sendDay,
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

    public function sendDay(): int
    {
        return $this->sendDay;
    }

    public function activeSince(): ?\DateTimeImmutable
    {
        return $this->activeSince;
    }

    public function isActive(): bool
    {
        return $this->activeSince !== null;
    }

    public function change(bool $active, int $sendDay, \DateTimeImmutable $now): void
    {
        $this->activeSince = $active ? ($this->activeSince ?? $now) : null;
        $this->sendDay = $sendDay;
    }
}
