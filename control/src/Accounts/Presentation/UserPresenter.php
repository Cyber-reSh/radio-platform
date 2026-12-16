<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;

final class UserPresenter
{
    /** @return array<string, mixed> */
    public static function me(User $user): array
    {
        return [
            'id' => $user->id()->toRfc4122(),
            'name' => $user->name(),
            'email' => $user->email(),
            'is_operator' => $user->isOperator(),
            'memberships' => array_map(static fn (Membership $m) => [
                'station' => $m->station()->slug(),
                'station_name' => $m->station()->name(),
                'role' => $m->role(),
            ], $user->memberships()),
        ];
    }
}
