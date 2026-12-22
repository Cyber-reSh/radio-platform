<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

/** Gewöhnliche Aufrufe nehmen nur kleine Körper an; Uploads und interne Lieferungen behalten ihre eigenen Grenzen (Issue 70). */
final class RequestBodyLimitTest extends ApiTestCase
{
    /** @param array<string, string> $server */
    private function post(string $uri, string $body, array $server = []): int
    {
        $this->client->request('POST', $uri, [], [], ['CONTENT_TYPE' => 'application/json'] + $server, $body);

        return $this->client->getResponse()->getStatusCode();
    }

    private static function body(int $kilobytes): string
    {
        return '{"email":"a@example.org","password":"'.str_repeat('x', $kilobytes * 1024).'"}';
    }

    public function testLargeJsonBodyIsRefusedWithAReadableMessage(): void
    {
        self::assertSame(413, $this->post('/api/login', self::body(300)));
        $error = json_decode((string) $this->client->getResponse()->getContent(), true)['error'];
        self::assertSame('request_too_large', $error['code']);
        self::assertStringContainsString('höchstens 256 KB', $error['message']);

        self::assertNotSame(413, $this->post('/api/login', self::body(100)), 'Unter der Grenze geht die Anfrage durch.');
    }

    public function testDeclaredLengthCountsBeforeTheBodyIsRead(): void
    {
        self::assertSame(413, $this->post('/api/login', '{}', ['HTTP_CONTENT_LENGTH' => (string) (300 * 1024)]));
    }

    public function testLimitComesFromSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('security.request_body_max_kb', 512, null);
        self::assertNotSame(413, $this->post('/api/login', self::body(300)));
        self::assertSame(413, $this->post('/api/login', self::body(600)));
    }

    public function testInternalDeliveriesAndUploadsKeepTheirOwnLimits(): void
    {
        self::assertNotSame(413, $this->post('/api/internal/encoder/events', self::body(300)), 'Interne Pfade sind ausgenommen.');

        $this->client->request('POST', '/api/stations/visador/logo', [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'HTTP_CONTENT_LENGTH' => (string) (900 * 1024)], str_repeat('x', 300 * 1024));
        self::assertNotSame(413, $this->client->getResponse()->getStatusCode(), 'Uploads laufen über die Grenzen der Datei.');

        $this->service(SettingsRegistry::class)->set('security.large_body_paths', ['/api/login'], null);
        self::assertNotSame(413, $this->post('/api/login', self::body(300)), 'Die Ausnahmen kommen aus der Einstellung.');
        self::assertSame(413, $this->post('/api/internal/encoder/events', self::body(300)));
    }
}
