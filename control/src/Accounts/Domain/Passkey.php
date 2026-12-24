<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Passkey eines Kontos: öffentlicher Schlüssel eines Geräts, mit dem sich die Person ohne Passwort anmeldet. Der geheime
 * Teil bleibt auf dem Gerät.
 */
#[ORM\Entity]
#[ORM\Table(name: 'passkeys')]
#[ORM\UniqueConstraint(name: 'passkeys_credential_key', columns: ['credential_id'])]
#[ORM\Index(name: 'passkeys_user_idx', columns: ['user_id'])]
class Passkey
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * @param string               $credentialId Kennung des Passkeys in Base64url, höchstens 1023 Byte
     * @param array<string, mixed> $record       Schlüssel, Zähler und Merkmale, wie die WebAuthn-Bibliothek sie ablegt
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 1400)]
        private string $credentialId,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $record,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    /** @return array<string, mixed> */
    public function record(): array
    {
        return $this->record;
    }

    /** @param array<string, mixed> $record neuer Stand mit dem Zähler des Geräts */
    public function recordUse(array $record, \DateTimeImmutable $at): void
    {
        $this->record = $record;
        $this->lastUsedAt = $at;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'name' => $this->name,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'last_used_at' => $this->lastUsedAt?->format(\DATE_ATOM),
        ];
    }
}
