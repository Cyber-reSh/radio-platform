<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

/** Ändernde API-Aufrufe aus dem Browser kommen nur von der Oberfläche selbst (Issue 54). */
final class OriginCheckTest extends ApiTestCase
{
    /** @param array<string, string> $server */
    private function changeName(array $server): void
    {
        $this->client->request('PATCH', '/api/stations/visador', [], [], ['CONTENT_TYPE' => 'text/plain'] + $server, '{"name":"Neu"}');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createStation();
        $this->login($this->createUser());
    }

    public function testForeignOriginIsRefused(): void
    {
        foreach (['https://evil.example', 'https://vw.localhost', 'null'] as $origin) {
            $this->changeName(['HTTP_ORIGIN' => $origin]);
            $this->assertStatus(403, $origin);
        }
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('foreign_origin', $body['error']['code']);
    }

    public function testOwnOriginIsAccepted(): void
    {
        $this->changeName(['HTTP_ORIGIN' => 'http://localhost']);
        $this->assertStatus(200);
    }

    public function testSameSiteRequestWithoutOriginIsRefused(): void
    {
        $this->changeName(['HTTP_SEC_FETCH_SITE' => 'same-site']);
        $this->assertStatus(403);
        $this->changeName(['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertStatus(200);
    }

    public function testClientsWithoutBrowserHeadersAreAccepted(): void
    {
        $this->changeName([]);
        $this->assertStatus(200);
    }

    public function testReadingIsNotAffected(): void
    {
        $this->client->request('GET', '/api/me', [], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->assertStatus(200);
    }

    public function testAllowedOriginsComeFromSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('security.allowed_origins', ['https://panel.example.org'], null);
        $this->changeName(['HTTP_ORIGIN' => 'https://panel.example.org']);
        $this->assertStatus(200);
    }
}
