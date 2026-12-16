<?php

declare(strict_types=1);

namespace App\Tests\Sound;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Sound\Application\SoundAgentException;
use App\Sound\Infrastructure\HttpSoundAgent;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\TestLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpSoundAgentTest extends ApiTestCase
{
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    private TestLogger $logger;

    /** @param list<MockResponse> $responses */
    private function agent(array $responses): HttpSoundAgent
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('', ['error' => 'keine Antwort']);
        });

        return new HttpSoundAgent($client, $this->service(PlatformConfig::class), $this->service(SettingsRegistry::class), 'agent-token', $this->logger = new TestLogger());
    }

    private function station(): Station
    {
        return $this->createStation('wismar', 'wismar.fm');
    }

    public function testApplySendsFloatsWithTokenAndTimeoutFromSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('sound.agent_timeout_ms', 750, null);
        $this->agent([new MockResponse('', ['http_code' => 204])])->apply($this->station(), ['on_air' => ['input_gain' => 0.0], 'active' => false]);

        [$method, $url, $options] = $this->requests[0];
        self::assertSame('PUT', $method);
        self::assertStringEndsWith('/stations/wismar/sound', $url);
        self::assertContains('Authorization: Bearer agent-token', $options['headers']);
        self::assertSame('{"on_air":{"input_gain":0.0},"active":false}', $options['body']);
        self::assertSame(0.75, $options['timeout']);
    }

    public function testErrorsOfTheAgentBecomeReadableMessages(): void
    {
        $station = $this->station();
        $cases = [
            [new MockResponse('{"error":{"code":"not_running","message":"Liquidsoap startet neu."}}', ['http_code' => 409]), 409, 'not_running', 'Liquidsoap startet neu.'],
            [new MockResponse('{"error":{"code":"unknown_station","message":"x"}}', ['http_code' => 404]), 409, 'encoder_not_ready', 'nächsten Abgleich'],
            [new MockResponse('{"error":{"code":"invalid_token","message":"x"}}', ['http_code' => 401]), 502, 'encoder_token', 'INTERNAL_TOKEN_ENCODER'],
            [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502]), 502, 'encoder_error', 'Status 502'],
            [new MockResponse('kein json', ['http_code' => 200]), 502, 'encoder_invalid_reply', 'unlesbaren Daten'],
            [new MockResponse('', ['error' => 'Connection refused']), 503, 'encoder_unreachable', 'Der Encoder antwortet gerade nicht.'],
        ];
        foreach ($cases as [$response, $status, $code, $text]) {
            try {
                $this->agent([$response])->meters($station);
                self::fail('Fehler erwartet für '.$code);
            } catch (SoundAgentException $e) {
                self::assertSame([$status, $code], [$e->status, $e->errorCode]);
                self::assertStringContainsString($text, $e->getMessage());
            }
        }
        self::assertStringNotContainsString('Connection refused', SoundAgentException::unreachable()->getMessage());
        self::assertTrue($this->logger->hasWarningThatContains('Connection refused'), 'Die Ursache steht im Log für Betreiber.');
    }

    public function testPreviewStreamUsesThePreviewPortAndTheToken(): void
    {
        $station = $this->station();
        $chunks = iterator_to_array($this->agent([new MockResponse(['abc', 'def'])])->previewStream($station, 60), false);

        self::assertSame('abcdef', implode('', $chunks));
        [, $url, $options] = $this->requests[0];
        $platform = $this->service(PlatformConfig::class);
        self::assertSame($platform->previewUrl($station->harborPort(), 'preview'), $url);
        self::assertSame(60.0, $options['max_duration']);
        self::assertStringContainsString('Basic '.base64_encode('control:agent-token'), implode("\n", $options['headers']));
    }
}
