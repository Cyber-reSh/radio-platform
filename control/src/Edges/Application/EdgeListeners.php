<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hörer je Mount an den Edge-Servern, wie eas sie zuletzt gemeldet hat. Die Live-Ansicht rechnet sie zu den Hörern am
 * Origin dazu und zieht dort die Verbindungen ab, mit denen die Edge-Server die Streams abholen: Icecast zählt jede
 * davon als Hörer.
 */
final class EdgeListeners
{
    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
        private EdgeDeployment $deployment,
    ) {
    }

    /**
     * Zahlen aus Berichten, die höchstens `edges.report_stale_seconds` alt sind; ältere gelten als unbekannt.
     *
     * @return array{listeners: array<string, int>, relays: array<string, int>} je Mount: Hörer an allen Edge-Servern
     *                                                                       und Verbindungen der Edge-Server zum Origin
     */
    public function perMount(\DateTimeImmutable $now): array
    {
        $since = $now->modify(\sprintf('-%d seconds', $this->settings->int('edges.report_stale_seconds')));
        $rows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT mount_listeners FROM edge_nodes WHERE mount_listeners IS NOT NULL AND last_reported_at >= :since',
            ['since' => $since],
            ['since' => Types::DATETIMETZ_IMMUTABLE],
        );
        // Mit RELAY_ON_DEMAND=1 holt ein Server einen Stream nur ab, solange bei ihm jemand hört.
        $onDemand = $this->deployment->relayOnDemand();
        $listeners = [];
        $relays = [];
        foreach ($rows as $row) {
            $mounts = \is_string($row) ? json_decode($row, true) : null;
            foreach (\is_array($mounts) ? $mounts : [] as $mount => $count) {
                if (!\is_string($mount) || !\is_int($count) || $count < 0) {
                    continue;
                }
                $listeners[$mount] = ($listeners[$mount] ?? 0) + $count;
                if (!$onDemand || $count > 0) {
                    $relays[$mount] = ($relays[$mount] ?? 0) + 1;
                }
            }
        }
        ksort($listeners);
        ksort($relays);

        return ['listeners' => $listeners, 'relays' => $relays];
    }
}
