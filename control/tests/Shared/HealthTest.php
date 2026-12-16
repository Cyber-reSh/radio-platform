<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Tests\Support\ApiTestCase;

final class HealthTest extends ApiTestCase
{
    public function testHealthReturnsOk(): void
    {
        self::assertSame(['status' => 'ok'], $this->json('GET', '/healthz'));
        $this->assertStatus(200);
    }

    public function testUnknownApiPathAnswersGermanJson(): void
    {
        $this->createUser();
        $body = $this->json('GET', '/api/does-not-exist');
        $this->assertStatus(404);
        self::assertSame('not_found', $body['error']['code']);
        self::assertSame('Diese Adresse gibt es nicht. Prüfe den Pfad.', $body['error']['message']);
    }

    public function testInvalidJsonIsExplained(): void
    {
        $this->client->request('POST', '/api/login', [], [], ['CONTENT_TYPE' => 'application/json'], '{kaputt');
        $this->assertStatus(400);
        self::assertStringContainsString('kein gültiges JSON', json_decode((string) $this->client->getResponse()->getContent(), true)['error']['message']);
    }
}
