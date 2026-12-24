<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'alerts_sent')]
#[ORM\Index(name: 'alerts_sent_station_idx', columns: ['station_id', 'sent_at'])]
class AlertSent
{
    public const SOURCE_DOWN = 'source_down';
    public const SOURCE_BACK = 'source_back';
    /** Häufung abgelehnter Anmeldungen der Zuspielung. */
    public const SOURCE_REJECTED = 'source_rejected';
    /** Die Zuspielung ist verbunden und sendet nur Stille. */
    public const SOURCE_SILENT = 'source_silent';
    public const SOUND_BACK = 'sound_back';
    /** DNS-Einträge eigener Domains fehlen, die Domain geht bald vom Netz. */
    public const HOST_MISSING = 'host_missing';
    /** Der Encoder startet mit den neuen Einstellungen nicht und läuft mit der vorherigen Fassung. */
    public const ENCODER_FALLBACK = 'encoder_fallback';
    public const ENCODER_CURRENT = 'encoder_current';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @param list<string> $recipients */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $sentAt,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $recipients,
        ?Uuid $id = null,
    ) {
        $this->id = $id ?? Uuid::v7();
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function sentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }
}
