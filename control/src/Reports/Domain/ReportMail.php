<?php

declare(strict_types=1);

namespace App\Reports\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Die Mail eines Monats an einen Empfänger. Je Empfänger und Monat gibt es genau einen Eintrag; er hält fest, ob sie
 * raus ist, und verhindert so eine zweite Mail nach einem Neustart.
 */
#[ORM\Entity]
#[ORM\Table(name: 'report_mails')]
#[ORM\UniqueConstraint(name: 'report_mails_unique', columns: ['recipient_id', 'period'])]
class ReportMail
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $failures = 0;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: ReportRecipient::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private ReportRecipient $recipient,
        #[ORM\Column(length: 7)]
        private string $period,
        /** Frühester nächster Versuch. */
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $nextAttemptAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function recipient(): ReportRecipient
    {
        return $this->recipient;
    }

    public function period(): string
    {
        return $this->period;
    }

    public function sentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function failures(): int
    {
        return $this->failures;
    }

    public function nextAttemptAt(): \DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    public function postpone(\DateTimeImmutable $until): void
    {
        $this->nextAttemptAt = $until;
    }

    public function markSent(\DateTimeImmutable $now): void
    {
        $this->sentAt = $now;
    }

    public function markFailed(): void
    {
        ++$this->failures;
    }
}
