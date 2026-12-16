<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use App\Stations\Infrastructure\StationVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Lädt einen Sender und prüft die Rechte. Wer den Sender nicht sehen darf, bekommt 404, damit fremde Kürzel geheim bleiben.
 */
final readonly class StationAccess
{
    public function __construct(private EntityManagerInterface $em, private Security $security)
    {
    }

    public function view(string $slug): Station
    {
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => mb_strtolower($slug)]);
        if ($station === null || !$this->security->isGranted(StationVoter::VIEW, $station)) {
            throw ApiException::notFound(sprintf('Den Sender „%s“ gibt es nicht, oder du gehörst nicht zu seinem Team.', $slug));
        }

        return $station;
    }

    public function manage(string $slug): Station
    {
        $station = $this->view($slug);
        if (!$this->security->isGranted(StationVoter::MANAGE, $station)) {
            throw ApiException::forbidden('Das darf nur ein Sender-Admin ändern. Frag den Admin deines Senders.');
        }

        return $station;
    }

    public function requireOperator(): void
    {
        if (!$this->security->isGranted('ROLE_OPERATOR')) {
            throw ApiException::forbidden('Das darf nur der Betrieb der Plattform.');
        }
    }
}
