<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Shared\Application\AuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Löst Einladungen ein. Wer von mehreren Sendern eingeladen wurde, bekommt mit dem Konto alle Teams (Issue 193). Offene
 * Einladungen für ein Konto, das auf anderem Weg entstand, löst die Anmeldung ein; so verhält sich auch die Einladung
 * einer Person, die schon ein Konto hat.
 */
final readonly class InvitationClaims
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Übernimmt alle offenen, gültigen Einladungen der Adresse des Kontos, $first zuerst, danach die neueste zuerst.
     * Gespeichert wird mit dem nächsten flush() des Aufrufers.
     *
     * @return int Zahl der eingelösten Einladungen
     */
    public function claim(User $user, ?Invitation $first = null): int
    {
        $now = $this->clock->now();
        /** @var list<Invitation> $open */
        $open = $this->em->createQuery('SELECT i FROM '.Invitation::class.' i WHERE i.email = :email AND i.acceptedAt IS NULL AND i.expiresAt > :now ORDER BY i.createdAt DESC, i.id DESC')
            ->setParameter('email', $user->email())
            ->setParameter('now', $now)
            ->getResult();
        if ($first !== null) {
            $open = [$first, ...array_filter($open, static fn (Invitation $i): bool => $i !== $first)];
        }
        $stations = [];
        foreach ($user->memberships() as $membership) {
            $stations[$membership->station()->id()->toRfc4122()] = true;
        }
        foreach ($open as $invitation) {
            $station = $invitation->station();
            if ($station === null) {
                $user->grantOperator();
            } elseif (!isset($stations[$station->id()->toRfc4122()])) {
                // Je Sender eine Mitgliedschaft: Eine bestehende Rolle bleibt, wie sie ist.
                $stations[$station->id()->toRfc4122()] = true;
                $this->em->persist(new Membership($user, $station, $invitation->role(), $now));
            }
            $invitation->accept($now);
            $this->audit->record($user, 'invitation.accepted', 'user', $user->id()->toRfc4122(), ['role' => $invitation->role(), 'station' => $station?->slug()]);
        }

        return \count($open);
    }
}
