<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Alerts\Application\AlertNotice;
use App\Alerts\Application\ChannelSender;
use App\Alerts\Domain\AlertChannel;
use App\Alerts\Domain\AlertSent;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Infrastructure\Crypto;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeAlertHttpClient;
use App\Tests\Support\FakeDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Was bei ntfy, Telegram und einem Webhook ankommt und wie Fehler gemeldet werden. */
final class ChannelSenderTest extends ApiTestCase
{
    private const BOT_TOKEN = '123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        FakeAlertHttpClient::forget();
        FakeDnsResolver::reset();
        FakeDnsResolver::address('ntfy.sh', ['198.51.100.7']);
        FakeDnsResolver::address('api.telegram.org', ['2001:db8:4::7', '198.51.100.8']);
        FakeDnsResolver::address('hooks.example.org', ['198.51.100.9']);
    }

    /** @param array<string, string> $config */
    private function channel(string $type, array $config): AlertChannel
    {
        return new AlertChannel($this->createStation('visador'), $type, null, $this->service(Crypto::class)->encrypt(json_encode($config, \JSON_THROW_ON_ERROR)), new \DateTimeImmutable());
    }

    private function notice(string $kind = AlertSent::SOURCE_DOWN): AlertNotice
    {
        return new AlertNotice($kind, 'Visador Radio: Die Zuspielung ist getrennt', 'Hörer hören Stille.', new \DateTimeImmutable('2026-12-24T03:00:00+01:00'));
    }

    /** @param array<string, string> $config */
    private function send(string $type, array $config, string $kind = AlertSent::SOURCE_DOWN): ?string
    {
        return $this->service(ChannelSender::class)->send($this->channel($type, $config), $this->notice($kind));
    }

    public function testNtfyGetsTitleTextPriorityAndLink(): void
    {
        self::assertNull($this->send('ntfy', ['server' => 'https://ntfy.sh', 'topic' => 'visador-abc', 'token' => 'tk_geheim']));

        $request = FakeAlertHttpClient::$requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://ntfy.sh/', $request['url']);
        self::assertSame('Bearer tk_geheim', FakeAlertHttpClient::header('Authorization'));
        $body = FakeAlertHttpClient::body();
        self::assertSame('visador-abc', $body['topic']);
        self::assertSame('Visador Radio: Die Zuspielung ist getrennt', $body['title']);
        self::assertSame('Hörer hören Stille.', $body['message']);
        self::assertSame(5, $body['priority']);
        self::assertStringEndsWith('/stations/visador/live', (string) $body['click']);
    }

    public function testNtfyPriorityFollowsTheSettingAndAllClearIsQuieter(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.ntfy_alarm_priority', 4, null);
        $config = ['server' => 'https://ntfy.sh', 'topic' => 'visador-abc'];
        $sender = $this->service(ChannelSender::class);
        $channel = $this->channel('ntfy', $config);
        $sender->send($channel, $this->notice());
        $sender->send($channel, $this->notice(AlertSent::SOURCE_BACK));

        self::assertSame(4, FakeAlertHttpClient::body(0)['priority']);
        self::assertSame(3, FakeAlertHttpClient::body(1)['priority']);
        self::assertNull(FakeAlertHttpClient::header('Authorization'));
    }

    public function testTelegramGetsOneMessageWithTheLink(): void
    {
        self::assertNull($this->send('telegram', ['bot_token' => self::BOT_TOKEN, 'chat_id' => '-100123']));

        self::assertSame('https://api.telegram.org/bot'.self::BOT_TOKEN.'/sendMessage', FakeAlertHttpClient::$requests[0]['url']);
        $body = FakeAlertHttpClient::body();
        self::assertSame('-100123', $body['chat_id']);
        self::assertStringStartsWith("Visador Radio: Die Zuspielung ist getrennt\n", (string) $body['text']);
        self::assertStringContainsString('/stations/visador/live', (string) $body['text']);
    }

    public function testWebhookIsSignedSoTheReceiverCanCheckIt(): void
    {
        self::assertNull($this->send('webhook', ['url' => 'https://hooks.example.org/a?b=c', 'secret' => 'geheim']));

        self::assertSame('https://hooks.example.org/a?b=c', FakeAlertHttpClient::$requests[0]['url']);
        $body = FakeAlertHttpClient::body();
        self::assertSame('source_down', $body['event']);
        self::assertSame(['slug' => 'visador', 'name' => 'Visador Radio'], $body['station']);
        self::assertSame('2026-12-24T03:00:00+01:00', $body['occurred_at']);
        $raw = FakeAlertHttpClient::$requests[0]['options']['body'];
        self::assertIsString($raw);
        self::assertSame('sha256='.hash_hmac('sha256', $raw, 'geheim'), FakeAlertHttpClient::header('X-Radio-Signature'));
    }

    public function testConnectionGoesToTheCheckedAddressAndFollowsNoRedirect(): void
    {
        $this->send('telegram', ['bot_token' => self::BOT_TOKEN, 'chat_id' => '1']);

        $options = FakeAlertHttpClient::$requests[0]['options'];
        self::assertSame(['api.telegram.org' => '198.51.100.8'], $options['resolve'], 'IPv4 zuerst, denn IPv6 fehlt in vielen Containern');
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(10.0, (float) $options['max_duration']);
    }

    public function testTargetThatMovedIntoTheInternalNetworkGetsNothing(): void
    {
        FakeDnsResolver::address('hooks.example.org', ['10.0.0.5']);

        self::assertStringContainsString('internes Netz', (string) $this->send('webhook', ['url' => 'https://hooks.example.org/a']));
        self::assertSame([], FakeAlertHttpClient::$requests);
    }

    public function testUnknownHostIsNamed(): void
    {
        FakeDnsResolver::remove('hooks.example.org');

        self::assertStringContainsString('hooks.example.org', (string) $this->send('webhook', ['url' => 'https://hooks.example.org/a']));
        self::assertSame([], FakeAlertHttpClient::$requests);
    }

    /** @param array<string, string> $config */
    #[DataProvider('refusals')]
    public function testRefusalIsTranslated(string $type, array $config, MockResponse $answer, string $expected): void
    {
        FakeAlertHttpClient::answer($answer);
        $error = (string) $this->send($type, $config);

        self::assertStringContainsString($expected, $error);
        self::assertStringNotContainsString(self::BOT_TOKEN, $error);
        self::assertStringNotContainsString('geheimer-pfad', $error);
    }

    /** @return iterable<string, array{string, array<string, string>, MockResponse, string}> */
    public static function refusals(): iterable
    {
        $ntfy = ['server' => 'https://ntfy.sh', 'topic' => 'a'];
        $telegram = ['bot_token' => self::BOT_TOKEN, 'chat_id' => '1'];
        $webhook = ['url' => 'https://hooks.example.org/geheimer-pfad'];
        yield 'ntfy verlangt Anmeldung' => ['ntfy', $ntfy, new MockResponse('', ['http_code' => 403]), 'Zugriffstoken'];
        yield 'ntfy bremst' => ['ntfy', $ntfy, new MockResponse('', ['http_code' => 429]), 'zu viele'];
        yield 'Telegram kennt das Token nicht' => ['telegram', $telegram, new MockResponse('{"ok":false,"description":"Unauthorized"}', ['http_code' => 401]), 'Bot-Token'];
        yield 'Telegram: Bot blockiert' => ['telegram', $telegram, new MockResponse('{"ok":false,"description":"Forbidden: bot was blocked by the user"}', ['http_code' => 403]), 'Start'];
        yield 'Webhook leitet weiter' => ['webhook', $webhook, new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://andere.example.org']]), 'leitet weiter'];
        yield 'Webhook mit Fehler' => ['webhook', $webhook, new MockResponse('', ['http_code' => 500]), 'HTTP 500'];
        yield 'keine Verbindung' => ['webhook', $webhook, new MockResponse('', ['error' => 'Could not connect to https://hooks.example.org/geheimer-pfad']), 'erreicht'];
    }
}
