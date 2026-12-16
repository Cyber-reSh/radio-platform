<?php

declare(strict_types=1);

namespace App\Settings\Presentation;

use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class SettingsController
{
    public function __construct(private SettingsRegistry $settings, private StationAccess $access)
    {
    }

    #[Route('/api/settings', name: 'api_settings_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $this->access->requireOperator();

        return new JsonResponse(['settings' => $this->settings->all()]);
    }

    #[Route('/api/settings/{key}', name: 'api_settings_update', methods: ['PATCH'], requirements: ['key' => '[a-z0-9_.]+'])]
    public function update(string $key, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $input = JsonInput::of($request);
        if ($input->bool('reset', 'Auf Vorgabe zurücksetzen')) {
            $this->settings->restoreDefault($key, $user);
        } else {
            $this->settings->set($key, $input->raw('value'), $user);
        }

        return new JsonResponse(['key' => $key, 'value' => $this->settings->get($key)]);
    }
}
