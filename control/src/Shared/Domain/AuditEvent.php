<?php

declare(strict_types=1);

namespace App\Shared\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'audit_events')]
#[ORM\Index(name: 'audit_events_created_idx', columns: ['created_at'])]
#[ORM\Index(name: 'audit_events_subject_idx', columns: ['subject_type', 'subject_id'])]
class AuditEvent
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $data */
    public function __construct(
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $actorId,
        #[ORM\Column(length: 100)]
        private string $action,
        #[ORM\Column(length: 50)]
        private string $subjectType,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $subjectId,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $data,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->createdAt = $createdAt;
    }

    /** @return array<string, mixed> */
    public function toArray(?string $actorName): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'actor' => $actorName,
            'action' => $this->action,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'data' => $this->data,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }

    public function actorId(): ?Uuid
    {
        return $this->actorId;
    }

    public function action(): string
    {
        return $this->action;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }
}
