<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use App\Edges\Application\ConsulException;
use App\Edges\Infrastructure\ConsulKvWriter;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ConsulKvWriterTest extends ApiTestCase
{
    private const DOWN = 'Consul antwortet nicht. Die Gruppen gelten weiter mit dem letzten Stand; prüfe den Dienst consul auf dem Origin.';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    /** @param list<MockResponse> $responses */
    private function writer(array $responses, string $address = 'http://consul.test:8500/', string $token = ''): ConsulKvWriter
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('', ['error' => 'keine Antwort']);
        });

        return new ConsulKvWriter($client, $this->service(SettingsRegistry::class), $address, $token);
    }

    public function testDocumentIsPutAndTheAnswerChecked(): void
    {
        $this->service(SettingsRegistry::class)->set('edges.consul_timeout_seconds', 9, null);
        $writer = $this->writer([new MockResponse('true')], token: 'consul-token');
        self::assertTrue($writer->isConfigured());

        $writer->put('test_node_groups', '{"groups":[]}');

        [$method, $url, $options] = $this->requests[0];
        self::assertSame('PUT', $method);
        self::assertSame('http://consul.test:8500/v1/kv/test_node_groups', $url);
        self::assertSame('{"groups":[]}', $options['body']);
        self::assertContains('X-Consul-Token: consul-token', $options['headers']);
        self::assertSame(9.0, $options['timeout']);
    }

    public function testNoTokenHeaderWithoutToken(): void
    {
        $this->writer([new MockResponse('true')])->put('eas_node_groups', '{}');

        foreach ($this->requests[0][2]['headers'] as $header) {
            self::assertStringNotContainsStringIgnoringCase('X-Consul-Token', $header);
        }
        self::assertSame(5.0, $this->requests[0][2]['timeout'], 'Die Vorgabe sind 5 Sekunden.');
    }

    public function testFailuresAreExplained(): void
    {
        $cases = [
            [new MockResponse('', ['error' => 'Connection refused']), self::DOWN],
            [new MockResponse('false'), 'Consul hat das Dokument nicht gespeichert'],
            [new MockResponse('Permission denied', ['http_code' => 403]), 'CONSUL_HTTP_TOKEN'],
            [new MockResponse('rpc error', ['http_code' => 500]), 'HTTP 500'],
        ];
        foreach ($cases as [$response, $text]) {
            try {
                $this->writer([$response], token: 'geheimes-consul-token')->put('eas_node_groups', '{}');
                self::fail('Erwartet war ein Fehler: '.$text);
            } catch (ConsulException $e) {
                self::assertStringContainsString($text, $e->getMessage());
                self::assertStringNotContainsString('geheimes-consul-token', $e->getMessage());
            }
        }
    }

    public function testWithoutAddressConsulIsOff(): void
    {
        $writer = $this->writer([], address: '');
        self::assertFalse($writer->isConfigured());

        $this->expectException(ConsulException::class);
        $this->expectExceptionMessage('CONSUL_HTTP_ADDR');
        $writer->put('eas_node_groups', '{}');
    }
}
