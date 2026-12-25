<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Edges\Domain\EdgeNode;
use App\Edges\Domain\NodeGroup;
use App\Settings\Application\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Alles, was die Seite „Edge-Server“ zeigt: Gruppen mit ihrem Stand, Server, Störungen und ob eas und Consul laufen.
 */
final readonly class EdgeOverview
{
    public function __construct(
        private EntityManagerInterface $em,
        private NodeGroups $groups,
        private NodeGroupSync $sync,
        private ConsulKv $consul,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $status = $this->sync->status();
        $received = $status->reportReceivedAt();
        $reported = [];
        foreach ($status->reportGroups() as $group) {
            $reported[(string) $group['name']] = [
                'provisioning' => $group['provisioning'],
                'ready' => $group['ready'],
                'active' => $group['active'],
                'draining' => $group['draining'],
                'usage_percent' => $group['usage_percent'],
                'message' => $group['message'],
            ];
        }
        $nodes = $this->em->getRepository(EdgeNode::class)->findBy([], ['hostname' => 'ASC']);

        return [
            'groups' => array_map(static fn (NodeGroup $group) => $group->toArray() + ['status' => $reported[$group->name()] ?? null], $this->groups->all()),
            'nodes' => array_map(static fn (EdgeNode $node) => $node->toArray($received), $nodes),
            'problems' => $status->reportProblems(),
            'eas' => $this->eas($received),
            'sync' => $this->sync->state(),
            'settings' => [
                'drain_listener_threshold' => $this->settings->int('edges.drain_listener_threshold'),
                'drain_max_duration_minutes' => $this->settings->int('edges.drain_max_duration_minutes'),
                'dns_redirect_duration_hours' => $this->settings->int('edges.dns_redirect_duration_hours'),
            ],
            'refresh_seconds' => $this->settings->int('edges.ui_refresh_seconds'),
        ];
    }

    /** @return array{state: string, last_report_at: ?string, message: ?string} */
    private function eas(?\DateTimeImmutable $received): array
    {
        $last = $received?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
        if (!$this->consul->isConfigured()) {
            return ['state' => 'off', 'last_report_at' => $last, 'message' => null];
        }
        if ($received === null) {
            return ['state' => 'never', 'last_report_at' => null, 'message' => 'eas hat sich noch nicht gemeldet. Läuft der Dienst auf dem Origin? Prüfe ihn mit „docker compose logs eas“.'];
        }
        if ($this->clock->now()->getTimestamp() - $received->getTimestamp() > $this->settings->int('edges.report_stale_seconds')) {
            return ['state' => 'stale', 'last_report_at' => $last, 'message' => 'eas meldet sich nicht mehr. Die Edge-Server laufen weiter; neue kommen erst wieder dazu, wenn eas läuft. Prüfe den Dienst mit „docker compose logs eas“.'];
        }

        return ['state' => 'ok', 'last_report_at' => $last, 'message' => null];
    }
}
