<?php

declare(strict_types=1);

namespace App\Stats\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** Verschickte Mails über ausbleibende Hörerdaten. Sie betreffen alle Sender. */
#[ORM\Entity]
#[ORM\Table(name: 'ingest_alerts')]
#[ORM\Index(name: 'ingest_alerts_sent_idx', columns: ['sent_at'])]
class IngestAlert
{
    public const SILENT = 'silent';
    public const RECOVERED = 'recovered';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @param list<string> $recipients */
    public function __construct(
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $sentAt,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $recipients,
    ) {
        $this->id = Uuid::v7();
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function sentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return $this->recipients;
    }
}
