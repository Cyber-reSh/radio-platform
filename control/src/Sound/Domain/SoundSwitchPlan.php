<?php

declare(strict_types=1);

namespace App\Sound\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Geplantes Ein- oder Ausschalten der Klangbearbeitung auf Sendung. Höchstens ein offener Plan je Sender.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sound_switch_plans')]
#[ORM\Index(name: 'sound_switch_plans_status_idx', columns: ['status'])]
class SoundSwitchPlan
{
    public const MODE_NOW = 'now';
    public const MODE_AT = 'at';
    public const MODE_QUIETEST = 'quietest';
    public const MODE_NO_LISTENERS = 'no_listeners';
    public const MODES = [self::MODE_NOW, self::MODE_AT, self::MODE_QUIETEST, self::MODE_NO_LISTENERS];

    public const ON_DEADLINE_RUN = 'run';
    public const ON_DEADLINE_CANCEL = 'cancel';
    public const ON_DEADLINE = [self::ON_DEADLINE_RUN, self::ON_DEADLINE_CANCEL];

    public const STATUS_PENDING = 'pending';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_PENDING;

    /** Seit wann niemand zuhört, solange der Plan darauf wartet. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zeroSince = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $listenersAtExecution = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $outcome = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param \DateTimeImmutable|null $runAt       Zeitpunkt bei „at“ und „quietest“
     * @param \DateTimeImmutable|null $windowStart Beginn des Fensters bei „quietest“ und „no_listeners“
     * @param \DateTimeImmutable|null $deadline    Ende des Fensters
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column]
        private bool $targetEnabled,
        #[ORM\Column(length: 20)]
        private string $mode,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $runAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $windowStart,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $deadline,
        #[ORM\Column(length: 10)]
        private string $onDeadline,
        #[ORM\Column]
        private bool $earlyWhenEmpty,
        #[ORM\Column(length: 180, nullable: true)]
        private ?string $createdBy,
        \DateTimeImmutable $now,
    ) {
        if (!\in_array($mode, self::MODES, true) || !\in_array($onDeadline, self::ON_DEADLINE, true)) {
            throw new \InvalidArgumentException('Unbekannte Art des Plans: '.$mode.'/'.$onDeadline);
        }
        $this->id = Uuid::v7();
        $this->createdAt = $now;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function targetEnabled(): bool
    {
        return $this->targetEnabled;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function runAt(): ?\DateTimeImmutable
    {
        return $this->runAt;
    }

    public function windowStart(): ?\DateTimeImmutable
    {
        return $this->windowStart;
    }

    public function deadline(): ?\DateTimeImmutable
    {
        return $this->deadline;
    }

    public function onDeadline(): string
    {
        return $this->onDeadline;
    }

    public function earlyWhenEmpty(): bool
    {
        return $this->earlyWhenEmpty;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function zeroSince(): ?\DateTimeImmutable
    {
        return $this->zeroSince;
    }

    public function markZero(?\DateTimeImmutable $since): void
    {
        $this->zeroSince = $since;
    }

    public function finish(string $status, string $outcome, ?int $listeners, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->outcome = mb_substr($outcome, 0, 500);
        $this->listenersAtExecution = $listeners;
        $this->finishedAt = $now;
    }

    public function finishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function outcome(): ?string
    {
        return $this->outcome;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'target_enabled' => $this->targetEnabled,
            'mode' => $this->mode,
            'run_at' => $this->runAt?->format(\DATE_ATOM),
            'window_start' => $this->windowStart?->format(\DATE_ATOM),
            'deadline' => $this->deadline?->format(\DATE_ATOM),
            'on_deadline' => $this->onDeadline,
            'early_when_empty' => $this->earlyWhenEmpty,
            'status' => $this->status,
            'zero_since' => $this->zeroSince?->format(\DATE_ATOM),
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'finished_at' => $this->finishedAt?->format(\DATE_ATOM),
            'listeners_at_execution' => $this->listenersAtExecution,
            'outcome' => $this->outcome,
        ];
    }
}
