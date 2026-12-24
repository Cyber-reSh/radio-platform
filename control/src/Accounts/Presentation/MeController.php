<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Domain\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class MeController
{
    public function __construct(private UserPresenter $presenter)
    {
    }

    #[Route('/api/me', name: 'api_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->presenter->me($user));
    }
}
