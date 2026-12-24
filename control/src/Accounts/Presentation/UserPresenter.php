<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\SecondFactorDuty;
use App\Accounts\Application\SecondFactors;
use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;

final readonly class UserPresenter
{
    public function __construct(private SecondFactors $secondFactors, private SecondFactorDuty $duty)
    {
    }

    /** @return array<string, mixed> das eigene Konto */
    public function me(User $user): array
    {
        $factor = $this->secondFactors->of($user);

        return [
            'id' => $user->id()->toRfc4122(),
            'name' => $user->name(),
            'email' => $user->email(),
            'is_operator' => $user->isOperator(),
            'memberships' => self::memberships($user),
            'second_factor' => [
                'enabled' => $factor !== null,
                'recovery_codes_left' => $factor?->recoveryCodesLeft() ?? 0,
                'setup_required' => $this->duty->isOpen($user),
            ],
        ];
    }

    /** @return list<array{station: string, station_name: string, role: string}> */
    public static function memberships(User $user): array
    {
        return array_map(static fn (Membership $m): array => [
            'station' => $m->station()->slug(),
            'station_name' => $m->station()->name(),
            'role' => $m->role(),
        ], $user->memberships());
    }
}
