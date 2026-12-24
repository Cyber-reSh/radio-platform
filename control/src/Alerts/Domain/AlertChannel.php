<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Weg, auf dem Alarme eines Senders zusätzlich zur Mail rausgehen. Ziel und Zugangsdaten stehen zusammen verschlüsselt in
 * `config`: Auch die Adresse eines Webhooks und das Thema bei ntfy reichen Fremden, um etwas zu schicken oder mitzulesen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'alert_channels')]
#[ORM\Index(name: 'alert_channels_station_idx', columns: ['station_id'])]
class AlertChannel
{
    public const TYPE_NTFY = 'ntfy';
    public const TYPE_TELEGRAM = 'telegram';
    public const TYPE_WEBHOOK = 'webhook';
    public const TYPES = [self::TYPE_NTFY, self::TYPE_TELEGRAM, self::TYPE_WEBHOOK];

    private const ERROR_MAX_LENGTH = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column]
    private bool $enabled = true;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastDeliveredAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastFailedAt = null;

    /** Grund des letzten Fehlschlags; null, sobald danach wieder etwas ankam. */
    #[ORM\Column(length: self::ERROR_MAX_LENGTH, nullable: true)]
    private ?string $lastError = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 10)]
        private string $type,
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $label,
        #[ORM\Column(type: Types::TEXT)]
        private string $configEncrypted,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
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

    public function type(): string
    {
        return $this->type;
    }

    public function label(): ?string
    {
        return $this->label;
    }

    public function configEncrypted(): string
    {
        return $this->configEncrypted;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function lastDeliveredAt(): ?\DateTimeImmutable
    {
        return $this->lastDeliveredAt;
    }

    public function lastFailedAt(): ?\DateTimeImmutable
    {
        return $this->lastFailedAt;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** Hält fest, wie der letzte Versand ausging: `$error` nennt den Grund, null heißt angekommen. */
    public function recordResult(?string $error, \DateTimeImmutable $at): void
    {
        if ($error === null) {
            $this->lastDeliveredAt = $at;
            $this->lastError = null;

            return;
        }
        $this->lastFailedAt = $at;
        $this->lastError = mb_strimwidth($error, 0, self::ERROR_MAX_LENGTH, '…');
    }
}
