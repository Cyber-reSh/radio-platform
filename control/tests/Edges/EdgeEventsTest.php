<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use App\Edges\Application\EdgeDeployment;
use App\Edges\Application\EdgeListeners;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeConsulKv;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class EdgeEventsTest extends ApiTestCase
{
    private const EAS = ['Authorization' => 'Bearer dev-eas-token-0123456789'];
    private const GROUP = [
        'name' => 'nord', 'capacity_tx_mbit' => 900, 'capacity_rx_mbit' => 400, 'scale_up_percent' => 65, 'scale_down_percent' => 25,
        'min_active' => 1, 'max_nodes' => 6, 'min_spare' => 0, 'max_spare' => 2, 'server_type' => 'cpx31', 'location' => 'nbg1',
    ];

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        FakeConsulKv::reset();
        $this->clock = new MockClock('2026-12-25 12:00:00');
        Clock::set($this->clock);
        $this->login($this->createUser());
        $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function node(string $hostname, string $state, array $change = []): array
    {
        return $change + [
            'hostname' => $hostname, 'group' => 'nord', 'state' => $state, 'since' => $this->clock->now()->getTimestamp() - 600,
            'addresses' => ['203.0.113.7', '2001:db8::7'], 'tx_bps' => 120_000_000, 'rx_bps' => 1_000_000, 'listeners' => 950, 'message' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array<string, mixed>       $change
     */
    private function report(array $nodes, array $change = []): mixed
    {
        return $this->json('POST', '/api/internal/edges/events', $change + [
            'sent_at' => $this->clock->now()->getTimestamp(),
            'nodes' => $nodes,
            'groups' => [['name' => 'nord', 'provisioning' => 0, 'ready' => 1, 'active' => 1, 'draining' => 0, 'usage_percent' => 13, 'message' => null]],
            'problems' => [],
        ], self::EAS);
    }

    public function testReportShowsNodesGroupsAndProblems(): void
    {
        $this->report(
            [
                $this->node('edge-nord-a1', 'active'),
                $this->node('edge-nord-b2', 'provisioning', ['addresses' => [], 'tx_bps' => null, 'rx_bps' => null, 'listeners' => null, 'message' => 'Hetzner legt keinen weiteren Server an: Das Limit des Projekts ist erreicht (resource_limit_exceeded). Nächster Versuch in 60 s.']),
            ],
            [
                'groups' => [['name' => 'nord', 'provisioning' => 1, 'ready' => 0, 'active' => 1, 'draining' => 0, 'usage_percent' => 13, 'message' => 'Die Höchstzahl von 6 Servern ist erreicht.']],
                'problems' => ['Cloudflare antwortet nicht.'],
            ],
        );
        $this->assertStatus(204);

        $body = $this->json('GET', '/api/edges');
        $this->assertStatus(200);
        self::assertSame('ok', $body['eas']['state']);
        self::assertSame(10, $body['refresh_seconds']);
        self::assertSame(['drain_listener_threshold' => 3, 'drain_max_duration_minutes' => 360, 'dns_redirect_duration_hours' => 24], $body['settings']);
        self::assertSame('2026-12-25T12:00:00+00:00', $body['eas']['last_report_at']);
        self::assertSame(['Cloudflare antwortet nicht.'], $body['problems']);
        self::assertSame(['provisioning' => 1, 'ready' => 0, 'active' => 1, 'draining' => 0, 'usage_percent' => 13, 'message' => 'Die Höchstzahl von 6 Servern ist erreicht.'], $body['groups'][0]['status']);
        self::assertSame(['edge-nord-a1', 'edge-nord-b2'], array_column($body['nodes'], 'hostname'));
        $active = $body['nodes'][0];
        self::assertSame(['nord', 'active', '2026-12-25T11:50:00+00:00', ['203.0.113.7', '2001:db8::7'], 120_000_000, 1_000_000, 950, null, true, 'none'], [
            $active['group'], $active['state'], $active['since'], $active['addresses'], $active['tx_bps'], $active['rx_bps'], $active['listeners'], $active['message'], $active['reported'], $active['credentials'],
        ]);
        $pending = $body['nodes'][1];
        self::assertSame(['provisioning', [], null, null], [$pending['state'], $pending['addresses'], $pending['tx_bps'], $pending['listeners']]);
        self::assertStringContainsString('resource_limit_exceeded', $pending['message']);

        // Der nächste Bericht ersetzt den Stand.
        $this->clock->modify('+15 seconds');
        $this->report([$this->node('edge-nord-a1', 'draining', ['listeners' => 12]), $this->node('edge-nord-b2', 'active')]);
        $body = $this->json('GET', '/api/edges');
        self::assertSame(['draining', 'active'], array_column($body['nodes'], 'state'));
        self::assertSame(12, $body['nodes'][0]['listeners']);
        self::assertSame([], $body['problems']);
        self::assertNull($body['groups'][0]['status']['message']);
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM edge_nodes'));
    }

    public function testNodesForgottenByEasDisappearOnceTheirCredentialsAreGone(): void
    {
        foreach (['edge-nord-a1', 'edge-nord-b2'] as $hostname) {
            $this->json('POST', "/api/internal/edges/$hostname/credentials", ['group' => 'nord'], self::EAS);
        }
        $this->report([$this->node('edge-nord-a1', 'active'), $this->node('edge-nord-b2', 'deprovisioned')]);
        $this->json('DELETE', '/api/internal/edges/edge-nord-b2/credentials', null, self::EAS);

        $this->clock->modify('+15 seconds');
        $this->report([]);

        $body = $this->json('GET', '/api/edges');
        self::assertSame(['edge-nord-a1'], array_column($body['nodes'], 'hostname'), 'Ohne Zugangsdaten und ohne Meldung ist der Server Geschichte.');
        self::assertFalse($body['nodes'][0]['reported'], 'Ein Server mit gültigen Zugangsdaten bleibt sichtbar, auch wenn eas ihn nicht mehr nennt.');
        self::assertSame('valid', $body['nodes'][0]['credentials']);
    }

    public function testSilentEasIsShownAfterTheConfiguredTime(): void
    {
        $body = $this->json('GET', '/api/edges');
        self::assertSame('never', $body['eas']['state']);
        self::assertStringContainsString('noch nicht gemeldet', $body['eas']['message']);

        $this->report([$this->node('edge-nord-a1', 'active')]);
        $this->clock->modify('+90 seconds');
        self::assertSame('ok', $this->json('GET', '/api/edges')['eas']['state'], 'Die Vorgabe sind 90 Sekunden.');
        $this->clock->modify('+1 second');
        $body = $this->json('GET', '/api/edges');
        self::assertSame('stale', $body['eas']['state']);
        self::assertStringContainsString('docker compose logs eas', $body['eas']['message']);

        $this->service(SettingsRegistry::class)->set('edges.report_stale_seconds', 300, null);
        $this->service(SettingsRegistry::class)->set('edges.ui_refresh_seconds', 45, null);
        $body = $this->json('GET', '/api/edges');
        self::assertSame(['ok', 45], [$body['eas']['state'], $body['refresh_seconds']]);
        $this->clock->modify('+210 seconds');
        self::assertSame('stale', $this->json('GET', '/api/edges')['eas']['state']);
    }

    /** Hörer je Mount jedes Edge-Servers gehen in die Live-Zahlen ein, solange eas sich meldet. */
    public function testListenersPerMountAreKeptForTheLiveNumbers(): void
    {
        $edges = $this->service(EdgeListeners::class);
        self::assertSame(['listeners' => [], 'relays' => []], $edges->perMount($this->clock->now()));

        $this->report([
            $this->node('edge-nord-a1', 'active', ['mounts' => ['/visador/mp3' => 40, '/wismar/mp3' => 0]]),
            $this->node('edge-nord-b2', 'draining', ['mounts' => ['/visador/mp3' => 5]]),
            // Ohne Messung nennt eas keine Mounts.
            $this->node('edge-nord-c3', 'ready', ['listeners' => null]),
        ]);
        $this->assertStatus(204);
        // Jeder Server hält je Mount eine Verbindung zum Origin; die zählt dort als Hörer.
        self::assertSame(
            ['listeners' => ['/visador/mp3' => 45, '/wismar/mp3' => 0], 'relays' => ['/visador/mp3' => 2, '/wismar/mp3' => 1]],
            $edges->perMount($this->clock->now()),
        );

        // Meldet sich eas länger nicht als edges.report_stale_seconds, gelten die Zahlen als unbekannt.
        $this->clock->modify('+91 seconds');
        self::assertSame(['listeners' => [], 'relays' => []], $edges->perMount($this->clock->now()));
        $this->service(SettingsRegistry::class)->set('edges.report_stale_seconds', 300, null);
        $this->clock->modify('+100 seconds');
        self::assertSame(['/visador/mp3' => 45, '/wismar/mp3' => 0], $edges->perMount($this->clock->now())['listeners']);

        // Ein neuer Bericht ersetzt die Zahlen; ein Server ohne Messung hat keine mehr.
        $this->report([
            $this->node('edge-nord-a1', 'active', ['mounts' => ['/visador/mp3' => 12]]),
            $this->node('edge-nord-b2', 'draining', ['listeners' => null]),
        ]);
        self::assertSame(['listeners' => ['/visador/mp3' => 12], 'relays' => ['/visador/mp3' => 1]], $edges->perMount($this->clock->now()));
        // Die Oberfläche bekommt die Zahlen je Mount nicht mit jedem Server geliefert.
        self::assertArrayNotHasKey('mounts', $this->json('GET', '/api/edges')['nodes'][0]);
    }

    /** Mit RELAY_ON_DEMAND=1 hält ein Server die Verbindung zum Origin nur, solange dort jemand hört. */
    public function testOnDemandRelaysCountAtTheOriginOnlyWithListeners(): void
    {
        $this->report([$this->node('edge-nord-a1', 'active', ['mounts' => ['/visador/mp3' => 40, '/wismar/mp3' => 0]])]);
        $onDemand = new EdgeListeners(
            $this->em(),
            $this->service(SettingsRegistry::class),
            new EdgeDeployment('https://app.radio.example', 'https://origin.radio.example', 'ghcr.io/beispiel', '', '', 'ICECAST_MAX_CLIENTS=5000,RELAY_ON_DEMAND=1', '/nirgends/edge.pem', '/nirgends/bundle.tar.gz', \dirname(__DIR__, 2)),
        );
        self::assertSame(
            ['listeners' => ['/visador/mp3' => 40, '/wismar/mp3' => 0], 'relays' => ['/visador/mp3' => 1]],
            $onDemand->perMount($this->clock->now()),
        );
    }

    public function testAnOlderReportDoesNotReplaceANewerOne(): void
    {
        $this->report([$this->node('edge-nord-a1', 'active')]);
        $this->report([$this->node('edge-nord-a1', 'provisioning')], ['sent_at' => $this->clock->now()->getTimestamp() - 30]);
        $this->assertStatus(204);

        self::assertSame('active', $this->json('GET', '/api/edges')['nodes'][0]['state']);
    }

    public function testInvalidReportsAreExplained(): void
    {
        $cases = [
            [['nodes' => 'x'], 'nodes'],
            [['sent_at' => 'gestern'], 'sent_at'],
            [['nodes' => [$this->node('edge-nord-a1', 'schläft')]], 'state'],
            [['nodes' => [$this->node('Edge Nord', 'active')]], 'hostname'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['addresses' => ['keine-adresse']])]], 'addresses'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['listeners' => -1])]], 'listeners'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['mounts' => 'alle'])]], 'mounts'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['mounts' => ['visador/mp3' => 3]])]], 'mounts'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['mounts' => ['/visador/mp3' => -3]])]], 'mounts'],
            [['nodes' => [$this->node('edge-nord-a1', 'active', ['mounts' => ['/mit leerzeichen' => 3]])]], 'mounts'],
            [['groups' => [['name' => 'nord']]], 'groups'],
            [['problems' => [['x' => 1]]], 'problems'],
        ];
        foreach ($cases as [$change, $text]) {
            $body = $this->report([], $change);
            $this->assertStatus(422, $text);
            self::assertSame('invalid_input', $body['error']['code']);
            self::assertStringContainsString($text, $body['error']['message']);
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM edge_nodes'));

        $body = $this->json('POST', '/api/internal/edges/events', ['sent_at' => 1, 'nodes' => [], 'groups' => [], 'problems' => []], ['Authorization' => 'Bearer dev-encoder-token']);
        $this->assertStatus(403);
        self::assertStringContainsString('INTERNAL_TOKEN_EAS', $body['error']['message']);

        $this->service(SettingsRegistry::class)->set('edges.report_max_kilobytes', 64, null);
        $body = $this->report([], ['problems' => [str_repeat('x', 70_000)]]);
        $this->assertStatus(413);
        self::assertStringContainsString('64 KB', $body['error']['message']);
    }

    public function testLongTextsAreCutAndCountsAreLimited(): void
    {
        $this->report([$this->node('edge-nord-a1', 'active', ['message' => str_repeat('ä', 900)])], ['problems' => array_fill(0, 80, 'Consul antwortet nicht.')]);
        $this->assertStatus(204);

        $body = $this->json('GET', '/api/edges');
        self::assertSame(500, mb_strlen($body['nodes'][0]['message']));
        self::assertCount(50, $body['problems']);
    }
}
