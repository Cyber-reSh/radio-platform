<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Edges\Domain\EdgeStatus;
use App\Edges\Domain\NodeGroup;
use App\Settings\Application\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Schreibt die Knotengruppen und die Fristen der Edge-Server als ein Dokument nach Consul. eas liest nur dort.
 * Die Datenbank bleibt maßgeblich: Scheitert das Schreiben, gilt in Consul der letzte Stand, und der Worker versucht
 * es im Abstand `edges.sync_interval_seconds` erneut.
 */
final readonly class NodeGroupSync
{
    private const KEY_PATTERN = '~^[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}$~';

    public function __construct(
        private EntityManagerInterface $em,
        private ConsulKv $consul,
        private SettingsRegistry $settings,
        private NodeGroups $groups,
        private ClockInterface $clock,
        private string $key,
    ) {
    }

    /** @return array<string, mixed> Das Dokument, wie eas es liest. */
    public function document(): array
    {
        return [
            'drain_listener_threshold' => $this->settings->int('edges.drain_listener_threshold'),
            'drain_max_duration_seconds' => $this->settings->int('edges.drain_max_duration_minutes') * 60,
            'dns_redirect_duration_seconds' => $this->settings->int('edges.dns_redirect_duration_hours') * 3600,
            'groups' => array_map(static fn (NodeGroup $group) => $group->toArray(), $this->groups->all()),
        ];
    }

    /**
     * Schreibt den aktuellen Stand und hält das Ergebnis fest.
     *
     * @return array{state: string, message: ?string, written_at: ?string}
     */
    public function sync(): array
    {
        if (!$this->consul->isConfigured()) {
            return $this->state();
        }
        $status = $this->status();
        try {
            if (preg_match(self::KEY_PATTERN, $this->key) !== 1) {
                throw new ConsulException('EAS_NODE_GROUPS_KEY ist kein gültiger Schlüssel für Consul. Erlaubt sind Buchstaben, Ziffern, Punkt, Unterstrich, Bindestrich und Schrägstrich, etwa eas_node_groups; derselbe Wert gehört in die Umgebung von eas.');
            }
            $this->consul->put($this->key, json_encode($this->document(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            $status->recordKv(null, $this->clock->now());
        } catch (ConsulException $e) {
            $status->recordKv($e->getMessage(), $this->clock->now());
        }
        $this->em->flush();

        return $this->state();
    }

    /** @return array{state: string, message: ?string, written_at: ?string} */
    public function state(): array
    {
        if (!$this->consul->isConfigured()) {
            return [
                'state' => 'off',
                'message' => 'Edge-Server sind auf dieser Plattform nicht eingerichtet: CONSUL_HTTP_ADDR ist leer. Gruppen lassen sich vorbereiten; sie wirken, sobald Consul und eas laufen (deploy/edge/README.md).',
                'written_at' => null,
            ];
        }
        $status = $this->status();
        $written = $status->kvWrittenAt()?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
        if ($status->kvError() !== null) {
            return ['state' => 'failed', 'message' => $status->kvError(), 'written_at' => $written];
        }

        return ['state' => $written === null ? 'pending' : 'ok', 'message' => null, 'written_at' => $written];
    }

    public function status(): EdgeStatus
    {
        $status = $this->em->find(EdgeStatus::class, EdgeStatus::ID);
        if ($status === null) {
            $status = new EdgeStatus();
            $this->em->persist($status);
        }

        return $status;
    }
}
