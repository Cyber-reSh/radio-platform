<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Delivery\Domain\CustomHost;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/** Erkennt Adressen, unter denen ein Sender selbst zu hören ist: Hörer-Adresse, Plattform-Host und eigene Domains. */
final readonly class OwnStreams
{
    public function __construct(private PlatformConfig $platform, private EntityManagerInterface $em)
    {
    }

    public function contains(Station $station, string $url): bool
    {
        $host = mb_strtolower(rtrim((string) parse_url($url, \PHP_URL_HOST), '.'));
        if ($host === mb_strtolower($this->platform->outHostFor($station->slug()))) {
            return true;
        }
        if ($host === mb_strtolower($this->platform->platformHost)) {
            return str_starts_with((string) parse_url($url, \PHP_URL_PATH), '/'.$station->slug().'/');
        }

        return $host !== '' && $this->em->getRepository(CustomHost::class)->findOneBy(['station' => $station, 'host' => $host]) !== null;
    }
}
