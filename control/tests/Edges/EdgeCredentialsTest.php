<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeConsulKv;

final class EdgeCredentialsTest extends ApiTestCase
{
    private const EAS = ['Authorization' => 'Bearer dev-eas-token-0123456789'];
    private const GROUP = [
        'name' => 'nord', 'capacity_tx_mbit' => 900, 'capacity_rx_mbit' => 400, 'scale_up_percent' => 65, 'scale_down_percent' => 25,
        'min_active' => 1, 'max_nodes' => 6, 'min_spare' => 0, 'max_spare' => 2, 'server_type' => 'cpx31', 'location' => 'nbg1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        FakeConsulKv::reset();
        $this->login($this->createUser());
        $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
    }

    /** @return array<string, string> */
    private function issue(string $hostname = 'edge-nord-a1b2c3d4'): array
    {
        $body = $this->json('POST', "/api/internal/edges/$hostname/credentials", ['group' => 'nord'], self::EAS);
        $this->assertStatus(201);

        return $body['values'];
    }

    private function ingest(string $token, string $node = 'edge-nord-a1b2c3d4'): mixed
    {
        return $this->json('POST', '/api/ingest/access-log', [['node' => $node, 'line' => '{"a":1}']], ['Authorization' => 'Bearer '.$token]);
    }

    public function testCredentialsAreOnlyShownOnce(): void
    {
        $values = $this->issue();
        self::assertMatchesRegularExpression('~^[0-9a-f]{64}$~', $values['EDGE_TOKEN']);
        self::assertMatchesRegularExpression('~^[0-9a-f]{48}$~', $values['RELAY_PASSWORD']);
        self::assertNotSame($values['EDGE_TOKEN'], $values['RELAY_PASSWORD']);

        $row = $this->em()->getConnection()->fetchAssociative("SELECT * FROM edge_nodes WHERE hostname = 'edge-nord-a1b2c3d4'");
        self::assertIsArray($row);
        self::assertSame('nord', $row['node_group']);
        self::assertSame(hash('sha256', $values['EDGE_TOKEN']), $row['token_hash']);
        self::assertSame(hash('sha256', $values['RELAY_PASSWORD']), $row['relay_password_hash']);
        $stored = json_encode($row, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($values['EDGE_TOKEN'], $stored);
        self::assertStringNotContainsString($values['RELAY_PASSWORD'], $stored);

        // Die Oberfläche zeigt den Server, aber weder Zugangsdaten noch deren Prüfsummen.
        $overview = $this->json('GET', '/api/edges');
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame('edge-nord-a1b2c3d4', $overview['nodes'][0]['hostname']);
        self::assertSame('valid', $overview['nodes'][0]['credentials']);
        foreach ([$values['EDGE_TOKEN'], $values['RELAY_PASSWORD'], $row['token_hash'], $row['relay_password_hash']] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }
        $audit = $this->em()->getConnection()->fetchAssociative("SELECT subject_id, data FROM audit_events WHERE action = 'edge.credentials_issued'");
        self::assertIsArray($audit);
        self::assertSame('edge-nord-a1b2c3d4', $audit['subject_id']);
        self::assertStringNotContainsString($values['EDGE_TOKEN'], (string) $audit['data']);

        // Ein zweites Ausstellen ersetzt die Zugangsdaten; die alten gelten nicht mehr.
        $this->ingest($values['EDGE_TOKEN']);
        $this->assertStatus(202);
        $second = $this->issue();
        self::assertNotSame($values['EDGE_TOKEN'], $second['EDGE_TOKEN']);
        self::assertNotSame($values['RELAY_PASSWORD'], $second['RELAY_PASSWORD']);
        $this->ingest($values['EDGE_TOKEN']);
        $this->assertStatus(401);
        $this->ingest($second['EDGE_TOKEN']);
        $this->assertStatus(202);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM edge_nodes'));
    }

    public function testRevokedEdgeTokenIsRejected(): void
    {
        $values = $this->issue();
        $other = $this->issue('edge-nord-ffffffff');

        $body = $this->ingest($values['EDGE_TOKEN']);
        $this->assertStatus(202);
        self::assertSame(['accepted' => 1, 'skipped' => 0], $body);
        self::assertSame('edge-nord-a1b2c3d4', $this->em()->getConnection()->fetchOne('SELECT node FROM ingest_batches'));

        // Das Token gilt nur für den eigenen Namen.
        $body = $this->ingest($values['EDGE_TOKEN'], 'edge-nord-ffffffff');
        $this->assertStatus(403);
        self::assertStringContainsString('edge-nord-a1b2c3d4', $body['error']['message']);

        $this->json('DELETE', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', null, self::EAS);
        $this->assertStatus(204);
        $body = $this->ingest($values['EDGE_TOKEN']);
        $this->assertStatus(401);
        self::assertSame('invalid_token', $body['error']['code']);
        $this->ingest($other['EDGE_TOKEN'], 'edge-nord-ffffffff');
        $this->assertStatus(202, 'Der andere Edge liefert weiter.');

        self::assertSame('revoked', $this->json('GET', '/api/edges')['nodes'][0]['credentials']);
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_events WHERE action = 'edge.credentials_revoked'"));

        // Ein zweites Löschen und ein unbekannter Name sind für eas kein Fehler, den es wiederholen müsste.
        $this->json('DELETE', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', null, self::EAS);
        $this->assertStatus(204);
        $body = $this->json('DELETE', '/api/internal/edges/edge-nord-00000000/credentials', null, self::EAS);
        $this->assertStatus(404);
        self::assertSame('edge_unknown', $body['error']['code']);
    }

    public function testOnlyEasIssuesCredentialsForKnownGroups(): void
    {
        $body = $this->json('POST', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', ['group' => 'nord'], ['Authorization' => 'Bearer dev-balancer-token']);
        $this->assertStatus(403);
        self::assertStringContainsString('INTERNAL_TOKEN_EAS', $body['error']['message']);
        $this->json('POST', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', ['group' => 'nord']);
        $this->assertStatus(401);

        $body = $this->json('POST', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', ['group' => 'west'], self::EAS);
        $this->assertStatus(422);
        self::assertSame('group_unknown', $body['error']['code']);
        self::assertStringContainsString('„west“', $body['error']['message']);

        foreach (['Edge_Nord', '-edge', str_repeat('a', 64)] as $hostname) {
            $body = $this->json('POST', "/api/internal/edges/$hostname/credentials", ['group' => 'nord'], self::EAS);
            $this->assertStatus(422, $hostname);
            self::assertStringContainsString('Name des Servers', $body['error']['message']);
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM edge_nodes'));
    }
}
