<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\IngestTokens;
use App\Stats\Infrastructure\IngestTokenAuthenticator;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class IngestTest extends ApiTestCase
{
    // Werte aus .env.test (INGEST_TOKENS), dort eigens für die Tests erzeugt.
    private const ORIGIN = ['Authorization' => 'Bearer test-ingest-origin-0123456789abcdef01'];
    private const EDGE = ['Authorization' => 'Bearer test-ingest-edge1-0123456789abcdef0123'];

    public function testBatchIsStoredAndQueued(): void
    {
        $body = $this->json('POST', '/api/ingest/access-log', [
            ['node' => 'origin', 'line' => '{"a":1}'],
            ['node' => 'origin', 'line' => '{"a":2}'],
        ], self::ORIGIN);
        $this->assertStatus(202);
        self::assertSame(['accepted' => 2, 'skipped' => 0], $body);

        $row = $this->db()->fetchAssociative('SELECT id, node, line_count, lines, processed_at FROM ingest_batches');
        self::assertIsArray($row);
        self::assertSame('origin', $row['node']);
        self::assertSame(2, $row['line_count']);
        self::assertNull($row['processed_at']);
        $lines = json_decode((string) $row['lines'], true);
        self::assertSame(['hash' => hash('sha256', '{"a":1}'), 'line' => '{"a":1}'], $lines[0]);

        $sent = $this->transport()->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ProcessIngestBatchMessage::class, $message);
        self::assertSame($row['id'], $message->batchId);
    }

    public function testDuplicateLinesInOneBatchAreStoredOnce(): void
    {
        $this->json('POST', '/api/ingest/access-log', [
            ['node' => 'origin', 'line' => 'gleich'],
            ['node' => 'origin', 'line' => 'gleich'],
            ['node' => 'origin', 'line' => 'anders'],
        ], self::ORIGIN);
        $this->assertStatus(202);
        self::assertSame(2, $this->db()->fetchOne('SELECT line_count FROM ingest_batches'));
    }

    public function testEmptyBatchIsAcceptedWithoutWork(): void
    {
        self::assertSame(['accepted' => 0, 'skipped' => 0], $this->json('POST', '/api/ingest/access-log', [], self::ORIGIN));
        $this->assertStatus(202);
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM ingest_batches'));
        self::assertCount(0, $this->transport()->getSent());
    }

    public function testMissingTokenIsExplained(): void
    {
        $body = $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => 'x']]);
        $this->assertStatus(401);
        self::assertSame('invalid_token', $body['error']['code']);
        self::assertStringContainsString('INGEST_TOKEN', $body['error']['message']);
    }

    public function testUnknownTokenIsRejected(): void
    {
        $body = $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => 'x']], ['Authorization' => 'Bearer '.str_repeat('f', 40)]);
        $this->assertStatus(401);
        self::assertStringContainsString('INGEST_TOKENS', $body['error']['message']);
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM ingest_batches'));
    }

    public function testNodeMustMatchToken(): void
    {
        $body = $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => 'x']], self::EDGE);
        $this->assertStatus(403);
        self::assertStringContainsString('„edge-1“', $body['error']['message']);

        $this->json('POST', '/api/ingest/access-log', [['node' => 'edge-1', 'line' => 'x']], self::EDGE);
        $this->assertStatus(202);
        self::assertSame('edge-1', $this->db()->fetchOne('SELECT node FROM ingest_batches'));
    }

    public function testOversizedBatchIsExplained(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.ingest_max_lines', 100, null);
        $lines = array_map(static fn (int $i): array => ['node' => 'origin', 'line' => 'zeile '.$i], range(1, 101));
        $body = $this->json('POST', '/api/ingest/access-log', $lines, self::ORIGIN);
        $this->assertStatus(413);
        self::assertSame('too_many_lines', $body['error']['code']);
        self::assertStringContainsString('höchstens 100', $body['error']['message']);

        $this->json('POST', '/api/ingest/access-log', \array_slice($lines, 0, 100), self::ORIGIN);
        $this->assertStatus(202);
    }

    /** Vector verwirft eine abgelehnte Lieferung ganz, also darf eine einzelne Zeile sie nie scheitern lassen. */
    public function testUnusableLinesAreSkippedAndTheRestIsStored(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.ingest_max_line_bytes', 1024, null);
        $body = $this->json('POST', '/api/ingest/access-log', [
            ['node' => 'origin', 'line' => 'kurz'],
            ['node' => 'origin', 'line' => str_repeat('x', 1025)],
            ['node' => 'origin'],
            'kein Eintrag',
            ['node' => 'origin', 'line' => str_repeat('y', 1024)],
        ], self::ORIGIN);
        $this->assertStatus(202);
        self::assertSame(['accepted' => 2, 'skipped' => 3], $body);
        $lines = json_decode((string) $this->db()->fetchOne('SELECT lines FROM ingest_batches'), true);
        self::assertSame(['kurz', str_repeat('y', 1024)], array_column($lines, 'line'));
    }

    public function testBatchWithoutUsableLinesIsAcceptedWithoutWork(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.ingest_max_line_bytes', 1024, null);
        $body = $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => str_repeat('x', 1025)]], self::ORIGIN);
        $this->assertStatus(202);
        self::assertSame(['accepted' => 0, 'skipped' => 1], $body);
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM ingest_batches'));
    }

    public function testMalformedBodyIsExplained(): void
    {
        $this->client->request('POST', '/api/ingest/access-log', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => self::ORIGIN['Authorization']], '[[[');
        $this->assertStatus(422);
        self::assertStringContainsString('kein gültiges JSON', json_decode((string) $this->client->getResponse()->getContent(), true)['error']['message']);

        $body = $this->json('POST', '/api/ingest/access-log', ['node' => 'origin', 'line' => 'x'], self::ORIGIN);
        $this->assertStatus(422);
        self::assertStringContainsString('Array', $body['error']['message']);
    }

    public function testShortTokenInConfigurationIsExplained(): void
    {
        $authenticator = new IngestTokenAuthenticator(new IngestTokens('origin=zu-kurz'), $this->service(\App\Edges\Application\EdgeCredentials::class));
        $request = Request::create('/api/ingest/access-log', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer zu-kurz']);
        try {
            $authenticator->authenticate($request);
            self::fail('Ein kurzes Token darf nicht gelten.');
        } catch (\Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException $e) {
            self::assertStringContainsString('kürzer als 32 Zeichen', $e->getMessageKey());
        }

        $authenticator = new IngestTokenAuthenticator(new IngestTokens('ohne-gleichheitszeichen'), $this->service(\App\Edges\Application\EdgeCredentials::class));
        $this->expectExceptionMessage('knoten=token');
        $authenticator->authenticate($request);
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
