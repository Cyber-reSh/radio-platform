<?php

declare(strict_types=1);

namespace App\Programme\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Regelmäßige Sendezeit in Ortszeit: Wochentag (1 = Montag), Beginn und Ende als HH:MM. Liegt das Ende vor dem Beginn,
 * endet die Sendung am Folgetag. Gültig von/bis begrenzen die Tage, an denen sie beginnt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'show_slots')]
class ShowSlot
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Show::class, inversedBy: 'slots')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Show $show,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $weekday,
        #[ORM\Column(length: 5)]
        private string $startsAt,
        #[ORM\Column(length: 5)]
        private string $endsAt,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $validFrom = null,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $validUntil = null,
    ) {
        if ($weekday < 1 || $weekday > 7) {
            throw new \InvalidArgumentException('Der Wochentag muss zwischen 1 (Montag) und 7 (Sonntag) liegen.');
        }
        if (preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $startsAt) !== 1 || preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $endsAt) !== 1) {
            throw new \InvalidArgumentException('Beginn und Ende stehen als HH:MM, etwa 06:00.');
        }
        if ($startsAt === $endsAt) {
            throw new \InvalidArgumentException('Beginn und Ende einer Sendezeit dürfen nicht gleich sein.');
        }
        $this->id = Uuid::v7();
    }

    public function show(): Show
    {
        return $this->show;
    }

    public function weekday(): int
    {
        return $this->weekday;
    }

    public function startsAt(): string
    {
        return $this->startsAt;
    }

    public function endsAt(): string
    {
        return $this->endsAt;
    }

    /** Beginnt eine Sendung dieser Sendezeit an diesem Tag (Ortszeit, Mitternacht)? */
    public function startsOn(\DateTimeImmutable $day): bool
    {
        $date = $day->format('Y-m-d');

        return (int) $day->format('N') === $this->weekday
            && ($this->validFrom === null || $date >= $this->validFrom->format('Y-m-d'))
            && ($this->validUntil === null || $date <= $this->validUntil->format('Y-m-d'));
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} Beginn und Ende am Tag $day (Ortszeit, Mitternacht) */
    public function onDay(\DateTimeImmutable $day): array
    {
        [$sh, $sm] = array_map('intval', explode(':', $this->startsAt));
        [$eh, $em] = array_map('intval', explode(':', $this->endsAt));
        $start = $day->setTime($sh, $sm);
        $end = $day->setTime($eh, $em);
        if ($this->endsAt < $this->startsAt) {
            $end = $day->modify('+1 day')->setTime($eh, $em);
        }

        return [$start, $end];
    }

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'weekday' => $this->weekday,
            'start' => $this->startsAt,
            'end' => $this->endsAt,
            'valid_from' => $this->validFrom?->format('Y-m-d'),
            'valid_until' => $this->validUntil?->format('Y-m-d'),
        ];
    }
}
