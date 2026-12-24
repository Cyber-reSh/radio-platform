<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Zweiter Faktor eines Kontos: Schlüssel für die Authenticator-App (verschlüsselt) und Prüfsummen der noch offenen
 * Wiederherstellungscodes. Den zuletzt benutzten Zeitschritt merkt sich der Datensatz, damit ein Code nur ein Mal gilt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'second_factors')]
#[ORM\UniqueConstraint(name: 'second_factors_user_key', columns: ['user_id'])]
class SecondFactor
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @param list<string> $recoveryCodes SHA-256 der offenen Codes */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::TEXT)]
        private string $secretEncrypted,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $recoveryCodes,
        #[ORM\Column(type: Types::BIGINT)]
        private int $lastUsedStep,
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

    public function secretEncrypted(): string
    {
        return $this->secretEncrypted;
    }

    public function lastUsedStep(): int
    {
        return $this->lastUsedStep;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function recoveryCodesLeft(): int
    {
        return \count($this->recoveryCodes);
    }

    /** @param list<string> $hashes */
    public function replaceRecoveryCodes(array $hashes): void
    {
        $this->recoveryCodes = $hashes;
    }
}
