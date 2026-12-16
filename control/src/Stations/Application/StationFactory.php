<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use App\Stations\Domain\StreamTemplate;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class StationFactory
{
    public function __construct(
        private EntityManagerInterface $em,
        private PortAllocator $ports,
        private Crypto $crypto,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Legt einen Sender mit allen Stream-Vorlagen für neue Sender an. Der Aufrufer flusht.
     */
    public function create(string $slug, string $name, ?User $actor): Station
    {
        $slug = mb_strtolower(trim($slug));
        if (!preg_match(Station::SLUG_PATTERN, $slug)) {
            throw ApiException::invalid('Das Kürzel darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten, 1 bis 40 Zeichen, zum Beispiel „radio-luebeck“.', ['slug' => 'Nur a-z, 0-9 und Bindestrich.']);
        }
        if ($this->em->getRepository(Station::class)->findOneBy(['slug' => $slug]) !== null) {
            throw ApiException::conflict('slug_taken', sprintf('Das Kürzel „%s“ ist schon vergeben. Wähle ein anderes.', $slug));
        }
        try {
            $port = $this->ports->allocate();
        } catch (PortRangeExhausted $e) {
            throw new ApiException(409, 'port_range_exhausted', $e->getMessage());
        }

        $station = new Station($slug, $name, $port, $this->clock->now());
        $station->setSourcePasswordEncrypted($this->crypto->encrypt(Crypto::randomSecret()));
        /** @var list<StreamTemplate> $templates */
        $templates = $this->em->getRepository(StreamTemplate::class)->findBy(['addToNewStations' => true], ['sort' => 'ASC']);
        foreach ($templates as $template) {
            $station->addStream(new StationStream($station, $template));
        }
        $this->em->persist($station);
        $this->audit->record($actor, 'station.created', 'station', $slug, ['name' => $name, 'harbor_port' => $port]);

        return $station;
    }
}
