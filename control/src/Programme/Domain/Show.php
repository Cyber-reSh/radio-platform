<?php

declare(strict_types=1);

namespace App\Programme\Domain;

use App\Stations\Domain\Station;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Eine Sendung im Sendeplan eines Senders, mit regelmäßigen Sendezeiten und einzelnen Ausnahmen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'shows')]
#[ORM\Index(name: 'shows_station_idx', columns: ['station_id'])]
class Show
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @var Collection<int, ShowSlot> */
    #[ORM\OneToMany(targetEntity: ShowSlot::class, mappedBy: 'show', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['weekday' => \SortDirection::Ascending, 'startsAt' => \SortDirection::Ascending])]
    private Collection $slots;

    /** @var Collection<int, ShowException> */
    #[ORM\OneToMany(targetEntity: ShowException::class, mappedBy: 'show', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $exceptions;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $description,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->slots = new ArrayCollection();
        $this->exceptions = new ArrayCollection();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function rename(string $name, ?string $description): void
    {
        $this->name = $name;
        $this->description = $description;
    }

    /** @return list<ShowSlot> */
    public function slots(): array
    {
        return array_values($this->slots->toArray());
    }

    /** @param list<ShowSlot> $slots */
    public function replaceSlots(array $slots): void
    {
        $this->slots->clear();
        foreach ($slots as $slot) {
            $this->slots->add($slot);
        }
    }

    /** @return list<ShowException> */
    public function exceptions(): array
    {
        $list = array_values($this->exceptions->toArray());
        usort($list, static fn (ShowException $a, ShowException $b): int => $a->sortKey() <=> $b->sortKey());

        return $list;
    }

    public function addException(ShowException $exception): void
    {
        $this->exceptions->add($exception);
    }

    public function removeException(ShowException $exception): void
    {
        $this->exceptions->removeElement($exception);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'name' => $this->name,
            'description' => $this->description,
            'slots' => array_map(static fn (ShowSlot $s): array => $s->toArray(), $this->slots()),
            'exceptions' => array_map(static fn (ShowException $e): array => $e->toArray(), $this->exceptions()),
        ];
    }
}
