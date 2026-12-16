<?php

declare(strict_types=1);

namespace App\Settings\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'settings')]
class Setting
{
    #[ORM\Column(type: Types::JSON)]
    private mixed $value;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $updatedBy;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'setting_key', length: 100)]
        private string $key,
        mixed $value,
        ?Uuid $updatedBy,
    ) {
        $this->change($value, $updatedBy);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function value(): mixed
    {
        return $this->value;
    }

    public function change(mixed $value, ?Uuid $updatedBy): void
    {
        $this->value = $value;
        $this->updatedBy = $updatedBy;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
