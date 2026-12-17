<?php

declare(strict_types=1);

namespace App\Programme\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Einzelner Termin abweichend vom Plan:
 * - nur `cancelledDate`: die Sendung fällt an diesem Tag aus (alle Sendezeiten, die an dem Tag beginnen);
 * - nur Beginn und Ende: ein zusätzlicher Termin;
 * - beides: verschoben, der Termin am Tag fällt aus und findet zur angegebenen Zeit statt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'show_exceptions')]
class ShowException
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Show::class, inversedBy: 'exceptions')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Show $show,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $cancelledDate,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $endsAt,
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $note = null,
    ) {
        if (($startsAt === null) !== ($endsAt === null)) {
            throw new \InvalidArgumentException('Ein Ersatztermin braucht Beginn und Ende.');
        }
        if ($startsAt !== null && $endsAt <= $startsAt) {
            throw new \InvalidArgumentException('Das Ende des Termins muss nach seinem Beginn liegen.');
        }
        if ($cancelledDate === null && $startsAt === null) {
            throw new \InvalidArgumentException('Gib den ausfallenden Tag, einen Termin oder beides an.');
        }
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function cancelledDate(): ?\DateTimeImmutable
    {
        return $this->cancelledDate;
    }

    public function startsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function endsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function sortKey(): string
    {
        return ($this->startsAt ?? $this->cancelledDate)?->format('Y-m-d H:i') ?? '';
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());

        return [
            'id' => $this->id->toRfc4122(),
            'kind' => match (true) {
                $this->cancelledDate !== null && $this->startsAt !== null => 'moved',
                $this->cancelledDate !== null => 'cancelled',
                default => 'extra',
            },
            'cancelled_date' => $this->cancelledDate?->format('Y-m-d'),
            'start' => $this->startsAt?->setTimezone($zone)->format(\DATE_ATOM),
            'end' => $this->endsAt?->setTimezone($zone)->format(\DATE_ATOM),
            'note' => $this->note,
        ];
    }
}
