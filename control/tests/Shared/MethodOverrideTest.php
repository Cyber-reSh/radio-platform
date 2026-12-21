<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Tests\Support\ApiTestCase;

/** Die Methode einer Anfrage ist die, die ankommt, auch mit Überschreib-Kopfzeile (Issue 55). */
final class MethodOverrideTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createStation();
        $this->login($this->createUser());
    }

    public function testOverrideHeaderDoesNotChangeTheMethod(): void
    {
        foreach (['PATCH', 'DELETE', 'GET'] as $method) {
            $this->client->request('POST', '/api/stations/visador', [], [], [
                'CONTENT_TYPE' => 'text/plain',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_HTTP_METHOD_OVERRIDE' => $method,
            ], '{"name":"Neu"}');
            $this->assertStatus(405, $method);
        }
    }

    public function testQueryParameterDoesNotChangeTheMethod(): void
    {
        $this->client->request('POST', '/api/stations/visador?_method=PATCH', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_ORIGIN' => 'http://localhost',
        ], '{"name":"Neu"}');
        $this->assertStatus(405);
    }
}
