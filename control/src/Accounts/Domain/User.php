<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'users_email_key', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(length: 255)]
    private string $passwordHash = '';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lockedAt = null;

    /** Jede Sitzung hält den Stand bei ihrer Anmeldung fest; eine höhere Zahl beendet alle älteren. */
    #[ORM\Column(options: ['default' => 0])]
    private int $sessionVersion = 0;

    /** @var Collection<int, Membership> */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'user', cascade: ['remove'])]
    private Collection $memberships;

    public function __construct(
        string $email,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column]
        private bool $isOperator,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->email = mb_strtolower(trim($email));
        $this->createdAt = $createdAt;
        $this->memberships = new ArrayCollection();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function email(): string
    {
        return $this->email;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function isOperator(): bool
    {
        return $this->isOperator;
    }

    public function grantOperator(): void
    {
        $this->isOperator = true;
    }

    public function setPasswordHash(string $hash): void
    {
        $this->passwordHash = $hash;
    }

    public function recordLogin(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    public function lastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Gesperrt kommt das Konto auf keinem Weg mehr herein, und seine Sitzungen enden. */
    public function lock(\DateTimeImmutable $at): void
    {
        $this->lockedAt = $at;
        $this->endSessions();
    }

    public function unlock(): void
    {
        $this->lockedAt = null;
    }

    public function isLocked(): bool
    {
        return $this->lockedAt !== null;
    }

    public function lockedAt(): ?\DateTimeImmutable
    {
        return $this->lockedAt;
    }

    /** Beendet alle Sitzungen außer der, die gerade das geänderte Konto speichert. */
    public function endSessions(): void
    {
        ++$this->sessionVersion;
    }

    /** Vergleicht das Konto der Sitzung mit dem aktuellen Stand; bei einem Unterschied endet die Sitzung. */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->id->equals($this->id)
            && $user->email === $this->email
            && $user->passwordHash === $this->passwordHash
            && $user->isOperator === $this->isOperator
            && $user->sessionVersion === $this->sessionVersion
            && !$user->isLocked();
    }

    /** @return list<Membership> */
    public function memberships(): array
    {
        return array_values($this->memberships->toArray());
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getRoles(): array
    {
        return $this->isOperator ? ['ROLE_USER', 'ROLE_OPERATOR'] : ['ROLE_USER'];
    }

    /** Seit Symfony 7.3 veraltet: Zugangsdaten werden in __serialize() entfernt, nicht hier. */
    #[\Deprecated('Seit Symfony 7.3 gibt es nichts mehr zu löschen.')]
    public function eraseCredentials(): void
    {
    }

    /** @return non-empty-string */
    public function getUserIdentifier(): string
    {
        if ($this->email === '') {
            throw new \LogicException('Ein Konto ohne E-Mail-Adresse kann sich nicht anmelden.');
        }

        return $this->email;
    }
}
