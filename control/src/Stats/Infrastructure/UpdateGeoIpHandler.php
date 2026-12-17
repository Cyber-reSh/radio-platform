<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UpdateGeoIpHandler
{
    public function __construct(private GeoIpUpdater $updater, private LoggerInterface $logger)
    {
    }

    public function __invoke(UpdateGeoIpMessage $message): void
    {
        try {
            $this->updater->update();
        } catch (GeoIpUpdateFailed $e) {
            // Kein Abbruch: Die bisherige Datenbank bleibt, der nächste Tag versucht es erneut.
            $this->logger->warning('GeoIP: {message}', ['message' => $e->getMessage()]);
        }
    }
}
