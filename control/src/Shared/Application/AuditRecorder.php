<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Accounts\Domain\User;
use App\Shared\Domain\AuditEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Hält Änderungen fest. record() legt den Eintrag an; gespeichert wird er mit dem nächsten flush() des Aufrufers.
 */
final readonly class AuditRecorder
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** @param array<string, mixed> $data */
    public function record(?User $actor, string $action, string $subjectType, ?string $subjectId, array $data = []): void
    {
        $this->em->persist(new AuditEvent($actor?->id(), $action, $subjectType, $subjectId, $data, $this->clock->now()));
    }
}
