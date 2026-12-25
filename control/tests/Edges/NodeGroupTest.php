<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use App\Edges\Infrastructure\SyncNodeGroupsHandler;
use App\Edges\Infrastructure\SyncNodeGroupsMessage;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeConsulKv;

final class NodeGroupTest extends ApiTestCase
{
    private const GROUP = [
        'name' => 'nord', 'capacity_tx_mbit' => 900, 'capacity_rx_mbit' => 400, 'scale_up_percent' => 65, 'scale_down_percent' => 25,
        'min_active' => 2, 'max_nodes' => 6, 'min_spare' => 1, 'max_spare' => 2, 'server_type' => 'cpx31', 'location' => 'nbg1',
    ];
    private const CONSUL_DOWN = 'Consul antwortet nicht. Die Gruppen gelten weiter mit dem letzten Stand; prüfe den Dienst consul auf dem Origin.';

    protected function setUp(): void
    {
        parent::setUp();
        FakeConsulKv::reset();
    }

    public function testGroupLimitsAreValidated(): void
    {
        $this->login($this->createUser());
        $cases = [
            [['scale_down_percent' => 65], 'scale_down_percent', 'Der Abbau (65 %) muss unter dem Ausbau (65 %) liegen'],
            [['scale_down_percent' => 80, 'scale_up_percent' => 70], 'scale_down_percent', 'Der Abbau (80 %) muss unter dem Ausbau (70 %) liegen'],
            [['min_active' => 7], 'min_active', '„Mindestens aktiv“ (7) darf höchstens so groß sein wie „Höchstens Server“ (6)'],
            [['min_spare' => 3], 'min_spare', '„Reserve mindestens“ (3) darf höchstens so groß sein wie „Reserve höchstens“ (2)'],
            [['min_active' => 5, 'min_spare' => 2], 'max_nodes', 'brauchen zusammen 7 Server, erlaubt sind höchstens 6'],
            [['min_active' => 0], 'min_active', 'Mindestens aktiv'],
            [['max_nodes' => 101], 'max_nodes', 'Höchstens Server'],
            [['capacity_tx_mbit' => 0], 'capacity_tx_mbit', 'Bandbreite zum Senden'],
            [['scale_up_percent' => 101], 'scale_up_percent', 'Ausbau'],
            [['name' => 'Nord 1'], 'name', 'Kleinbuchstaben, Ziffern und Bindestriche'],
            [['name' => str_repeat('a', 33)], 'name', 'Name'],
            [['server_type' => 'CPX 31'], 'server_type', 'etwa cpx21'],
            [['location' => ''], 'location', 'Standort'],
        ];
        foreach ($cases as [$change, $field, $text]) {
            $body = $this->json('POST', '/api/edges/groups', $change + self::GROUP);
            $this->assertStatus(422, json_encode($change, \JSON_THROW_ON_ERROR));
            self::assertStringContainsString($text, $body['error']['message']);
            self::assertArrayHasKey($field, $body['error']['fields'], $body['error']['message']);
        }
        self::assertSame([], FakeConsulKv::$writes, 'Eine abgelehnte Gruppe erreicht Consul nicht.');

        $body = $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
        self::assertSame(self::GROUP, array_intersect_key($body['group'], self::GROUP));

        $body = $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(409);
        self::assertSame('group_exists', $body['error']['code']);
        self::assertStringContainsString('„nord“', $body['error']['message']);

        // Auch beim Ändern gelten die Regeln, und zwar gegen die gespeicherten Werte.
        $body = $this->json('PATCH', '/api/edges/groups/nord', ['max_nodes' => 2]);
        $this->assertStatus(422);
        self::assertStringContainsString('brauchen zusammen 3 Server, erlaubt sind höchstens 2', $body['error']['message']);
        $body = $this->json('PATCH', '/api/edges/groups/nord', ['name' => 'sued']);
        $this->assertStatus(422);
        self::assertStringContainsString('Der Name einer Gruppe steht in den Namen ihrer Server', $body['error']['message']);
        $this->json('PATCH', '/api/edges/groups/west', ['max_nodes' => 2]);
        $this->assertStatus(404);
    }

    public function testKvIsWrittenOnChange(): void
    {
        $user = $this->createUser();
        $this->login($user);

        $body = $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
        self::assertSame('ok', $body['sync']['state']);
        self::assertCount(1, FakeConsulKv::$writes);
        self::assertSame('test_node_groups', FakeConsulKv::$writes[0][0], 'Der Schlüssel kommt aus EAS_NODE_GROUPS_KEY.');
        self::assertSame([
            'drain_listener_threshold' => 3,
            'drain_max_duration_seconds' => 21600,
            'dns_redirect_duration_seconds' => 86400,
            'groups' => [self::GROUP],
        ], FakeConsulKv::lastDocument());

        $settings = $this->service(SettingsRegistry::class);
        $settings->set('edges.drain_listener_threshold', 10, $user);
        $settings->set('edges.drain_max_duration_minutes', 30, $user);
        $settings->set('edges.dns_redirect_duration_hours', 2, $user);
        $this->json('POST', '/api/edges/groups', ['name' => 'sued', 'min_active' => 1, 'min_spare' => 0, 'max_spare' => 0] + self::GROUP);
        $this->assertStatus(201);
        $body = $this->json('PATCH', '/api/edges/groups/nord', ['max_nodes' => 9, 'scale_up_percent' => 80]);
        $this->assertStatus(200);
        self::assertSame(9, $body['group']['max_nodes']);

        $document = FakeConsulKv::lastDocument();
        self::assertSame([10, 1800, 7200], [$document['drain_listener_threshold'], $document['drain_max_duration_seconds'], $document['dns_redirect_duration_seconds']]);
        self::assertSame(['nord', 'sued'], array_column($document['groups'], 'name'));
        self::assertSame([9, 80, 25], [$document['groups'][0]['max_nodes'], $document['groups'][0]['scale_up_percent'], $document['groups'][0]['scale_down_percent']]);

        $body = $this->json('DELETE', '/api/edges/groups/nord');
        $this->assertStatus(200);
        self::assertStringContainsString('„nord“', $body['message']);
        self::assertSame(['sued'], array_column(FakeConsulKv::lastDocument()['groups'], 'name'));

        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_events WHERE action LIKE 'edge.%' ORDER BY created_at, id");
        self::assertSame(['edge.group_created', 'edge.group_created', 'edge.group_updated', 'edge.group_deleted'], $actions);
    }

    public function testChangedSettingsReachConsulWithTheNextSync(): void
    {
        $user = $this->createUser();
        $this->login($user);
        $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->service(SettingsRegistry::class)->set('edges.drain_listener_threshold', 25, $user);

        ($this->service(SyncNodeGroupsHandler::class))(new SyncNodeGroupsMessage());

        self::assertCount(2, FakeConsulKv::$writes);
        self::assertSame(25, FakeConsulKv::lastDocument()['drain_listener_threshold']);
    }

    public function testConsulDownIsShown(): void
    {
        $this->login($this->createUser());
        FakeConsulKv::$failure = self::CONSUL_DOWN;

        $body = $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201, 'Die Gruppe ist gespeichert, auch wenn Consul gerade fehlt.');
        self::assertSame('failed', $body['sync']['state']);
        self::assertSame(self::CONSUL_DOWN, $body['sync']['message']);

        $body = $this->json('GET', '/api/edges');
        self::assertSame('failed', $body['sync']['state']);
        self::assertSame(self::CONSUL_DOWN, $body['sync']['message']);
        self::assertSame(['nord'], array_column($body['groups'], 'name'));

        // Der Worker versucht es von selbst weiter.
        ($this->service(SyncNodeGroupsHandler::class))(new SyncNodeGroupsMessage());
        self::assertSame('failed', $this->json('GET', '/api/edges')['sync']['state']);

        FakeConsulKv::$failure = null;
        $body = $this->json('POST', '/api/edges/sync');
        $this->assertStatus(200);
        self::assertSame('ok', $body['sync']['state']);
        self::assertNull($body['sync']['message']);
        self::assertNotNull($body['sync']['written_at']);
        self::assertSame(['nord'], array_column(FakeConsulKv::lastDocument()['groups'], 'name'));
    }

    public function testWithoutConsulGroupsAreOnlyPrepared(): void
    {
        $this->login($this->createUser());
        FakeConsulKv::$configured = false;

        $body = $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
        self::assertSame('off', $body['sync']['state']);
        self::assertStringContainsString('CONSUL_HTTP_ADDR', $body['sync']['message']);
        self::assertSame([], FakeConsulKv::$writes);

        $body = $this->json('GET', '/api/edges');
        self::assertSame('off', $body['eas']['state']);
    }

    public function testOnlyOperatorsManageGroups(): void
    {
        $this->json('GET', '/api/edges');
        $this->assertStatus(401);

        $this->login($this->createUser('team@example.org', false));
        foreach ([['GET', '/api/edges'], ['POST', '/api/edges/groups'], ['PATCH', '/api/edges/groups/nord'], ['DELETE', '/api/edges/groups/nord'], ['POST', '/api/edges/sync']] as [$method, $uri]) {
            $body = $this->json($method, $uri, $method === 'GET' ? null : self::GROUP);
            $this->assertStatus(403, "$method $uri");
            self::assertStringContainsString('Betrieb', $body['error']['message']);
        }
        self::assertSame([], FakeConsulKv::$writes);
    }
}
