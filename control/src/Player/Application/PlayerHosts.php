<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Delivery\Domain\CustomHost;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/** Ordnet den Host einer öffentlichen Player-Anfrage dem Sender zu: Hörer-Adresse oder geprüfte eigene Domain. */
final readonly class PlayerHosts
{
    public function __construct(private EntityManagerInterface $em, private PlatformConfig $platform)
    {
    }

    public function station(string $host): ?Station
    {
        $host = mb_strtolower(rtrim(explode(':', $host, 2)[0], '.'));
        $slug = $this->platform->stationSlugFromOutHost($host);
        if ($slug !== null) {
            $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => $slug]);

            return $station instanceof Station && $station->isEnabled() ? $station : null;
        }
        $custom = $this->em->getRepository(CustomHost::class)->findOneBy(['host' => $host] + CustomHost::READY);

        return $custom instanceof CustomHost && $custom->station()->isEnabled() ? $custom->station() : null;
    }

    /** Adresse, unter der Player und Streams eines Senders öffentlich erreichbar sind. */
    public function baseUrl(Station $station, ?string $host): string
    {
        return 'https://'.($host ?? $this->platform->outHostFor($station->slug()));
    }
}
