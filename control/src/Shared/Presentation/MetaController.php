<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\SpamFolderNotice;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final readonly class MetaController
{
    public function __construct(private string $projectDir, private PlatformConfig $platform, private SettingsRegistry $settings)
    {
    }

    #[Route('/api/meta', name: 'api_meta', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $versionFile = $this->projectDir.'/VERSION';

        return new JsonResponse([
            'spam_folder_notice' => SpamFolderNotice::TEXT,
            'version' => is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : 'dev',
            'platform_name' => $this->settings->string('platform.name'),
            'platform_host' => $this->platform->platformHost,
            'ingest_host' => $this->platform->ingestHost,
            'request_timeout_seconds' => $this->settings->int('ui.request_timeout_seconds'),
            'upload_timeout_seconds' => $this->settings->int('ui.upload_timeout_seconds'),
        ]);
    }
}
