<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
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

    /**
     * Sender, die das Konto sehen darf, nach Name sortiert: für den Betrieb alle, sonst die eigenen.
     *
     * @return list<Station>
     */
    public function visibleStations(User $user): array
    {
        if ($user->isOperator()) {
            /** @var list<Station> $stations */
            $stations = $this->em->getRepository(Station::class)->findBy([], ['name' => 'ASC']);

            return $stations;
        }
        $stations = array_map(
            static fn (Membership $m): Station => $m->station(),
            array_values(array_filter($user->memberships(), static fn (Membership $m): bool => $m->role() !== Membership::ROLE_ADVERTISER)),
        );
        usort($stations, static fn (Station $a, Station $b): int => strcmp($a->name(), $b->name()));

        return $stations;
    }

    /** Sender, dessen Mediadaten das Konto sehen darf: Betrieb, Team und Werbekunden mit Zugriff. */
    public function reports(string $slug): Station
    {
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => mb_strtolower($slug)]);
        if ($station === null || !$this->security->isGranted(StationVoter::REPORTS, $station)) {
            throw ApiException::notFound(\sprintf('Den Sender „%s“ gibt es nicht, oder du hast keinen Zugriff auf seine Mediadaten.', $slug));
        }

        return $station;
    }

    public function manage(string $slug): Station
    {
        $station = $this->view($slug);
        if (!$this->mayManage($station)) {
            throw ApiException::forbidden('Das darf nur ein Sender-Admin ändern. Frag den Admin deines Senders.');
        }

        return $station;
    }

    public function mayManage(Station $station): bool
    {
        return $this->security->isGranted(StationVoter::MANAGE, $station);
    }

    public function requireOperator(): void
    {
        if (!$this->security->isGranted('ROLE_OPERATOR')) {
            throw ApiException::forbidden('Das darf nur der Betrieb der Plattform.');
        }
    }
}
