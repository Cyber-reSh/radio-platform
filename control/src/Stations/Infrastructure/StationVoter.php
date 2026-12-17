<?php

declare(strict_types=1);

namespace App\Stations\Infrastructure;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Stations\Domain\Station;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Rechte an einem Sender: Betrieb immer, Sender-Admin sehen und ändern, Sender-Team nur sehen. Werbekunden sehen nur
 * die Mediadaten (REPORTS), sonst nichts vom Sender.
 *
 * @extends Voter<string, Station>
 */
final class StationVoter extends Voter
{
    public const VIEW = 'STATION_VIEW';
    public const MANAGE = 'STATION_MANAGE';
    public const REPORTS = 'STATION_REPORTS';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::MANAGE, self::REPORTS], true) && $subject instanceof Station;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        if ($user->isOperator()) {
            return true;
        }
        foreach ($user->memberships() as $membership) {
            if ($membership->station()->id()->equals($subject->id())) {
                return match ($attribute) {
                    self::REPORTS => true,
                    self::VIEW => $membership->role() !== Membership::ROLE_ADVERTISER,
                    default => $membership->role() === Membership::ROLE_STATION_ADMIN,
                };
            }
        }

        return false;
    }
}
