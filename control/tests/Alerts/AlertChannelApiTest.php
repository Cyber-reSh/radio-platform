<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertChannel;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeAlertHttpClient;
use App\Tests\Support\FakeDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Kanäle für Alarme anlegen, prüfen, testen und entfernen. */
final class AlertChannelApiTest extends ApiTestCase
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
        $this->createStation('visador');
    }

    /** @param array<string, mixed> $body */
    private function create(array $body, int $status = 201): mixed
    {
        $result = $this->json('POST', '/api/stations/visador/alert-channels', $body);
        $this->assertStatus($status);

        return $result;
    }

    public function testChannelIsStoredEncryptedAndSecretsAreNeverReturned(): void
    {
        $this->login($this->createUser());

        $channel = $this->create(['type' => 'telegram', 'label' => 'Bereitschaft', 'bot_token' => self::BOT_TOKEN, 'chat_id' => '-100123']);
        self::assertSame('telegram', $channel['type']);
        self::assertSame('-100123', $channel['target']);
        self::assertTrue($channel['enabled']);
        $this->create(['type' => 'webhook', 'url' => 'https://hooks.example.org/geheimer/pfad', 'secret' => 'unterschrift-geheim']);

        $list = $this->json('GET', '/api/stations/visador/alert-channels');
        $content = (string) $this->client->getResponse()->getContent();
        self::assertCount(2, $list['channels']);
        self::assertSame('hooks.example.org', $list['channels'][1]['target']);
        self::assertSame('https://ntfy.sh', $list['ntfy_server']);
        $stored = json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM alert_channels'), \JSON_THROW_ON_ERROR);
        $audit = json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM audit_events'), \JSON_THROW_ON_ERROR);
        foreach ([self::BOT_TOKEN, 'geheimer', 'unterschrift-geheim'] as $secret) {
            self::assertStringNotContainsString($secret, $content);
            self::assertStringNotContainsString($secret, $stored);
            self::assertStringNotContainsString($secret, $audit);
        }
    }

    public function testNtfyUsesTheServerFromTheSettingsWhenNoneIsGiven(): void
    {
        $this->login($this->createUser());
        FakeDnsResolver::address('push.example.org', ['198.51.100.10']);
        $this->service(SettingsRegistry::class)->set('alerts.ntfy_server', 'https://push.example.org', null);

        self::assertSame('push.example.org/visador-abc', $this->create(['type' => 'ntfy', 'topic' => 'visador-abc'])['target']);
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidChannels')]
    public function testInvalidChannelIsRefusedWithTheReason(array $body, string $field, string $reason): void
    {
        $this->login($this->createUser());

        $result = $this->create($body, 422);
        self::assertStringContainsString($reason, $result['error']['message']);
        self::assertArrayHasKey($field, $result['error']['fields']);
        self::assertSame(0, $this->em()->getRepository(AlertChannel::class)->count([]));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function invalidChannels(): iterable
    {
        yield 'Thema mit Leerzeichen' => [['type' => 'ntfy', 'topic' => 'mein thema'], 'topic', 'Buchstaben, Ziffern'];
        yield 'Token ohne Doppelpunkt' => [['type' => 'telegram', 'bot_token' => 'abc', 'chat_id' => '1'], 'bot_token', '@BotFather'];
        yield 'Chat als Name' => [['type' => 'telegram', 'bot_token' => self::BOT_TOKEN, 'chat_id' => 'Studio'], 'chat_id', 'Zahl'];
        yield 'Webhook ohne TLS' => [['type' => 'webhook', 'url' => 'http://hooks.example.org/a'], 'url', 'https://'];
        yield 'Webhook ins interne Netz' => [['type' => 'webhook', 'url' => 'https://10.0.0.5/a'], 'url', 'internes Netz'];
        yield 'Webhook an einen Dienst der Plattform' => [['type' => 'webhook', 'url' => 'https://control/a'], 'url', 'internes Netz'];
        yield 'ntfy-Server im internen Netz' => [['type' => 'ntfy', 'server' => 'https://192.168.1.4', 'topic' => 'a'], 'server', 'internes Netz'];
        yield 'keine Adresse' => [['type' => 'webhook', 'url' => 'https://'], 'url', 'https://'];
    }

    public function testPlainHttpIsAllowedWhenTheOperatorTurnsTheRuleOff(): void
    {
        $this->login($this->createUser());
        $this->service(SettingsRegistry::class)->set('alerts.channels_require_https', false, null);

        $this->create(['type' => 'webhook', 'url' => 'http://hooks.example.org/a']);
    }

    public function testNumberOfChannelsIsLimitedByTheSetting(): void
    {
        $this->login($this->createUser());
        $this->service(SettingsRegistry::class)->set('alerts.max_channels', 1, null);
        $this->create(['type' => 'ntfy', 'topic' => 'eins']);

        self::assertStringContainsString('höchstens 1', $this->create(['type' => 'ntfy', 'topic' => 'zwei'], 409)['error']['message']);
    }

    public function testTestAlarmReportsSuccessAndKeepsTheResult(): void
    {
        $this->login($this->createUser());
        $channel = $this->create(['type' => 'ntfy', 'topic' => 'visador-abc', 'token' => 'tk_geheim']);

        $result = $this->json('POST', '/api/stations/visador/alert-channels/'.$channel['id'].'/test');
        $this->assertStatus(200);
        self::assertStringContainsString('ntfy.sh/visador-abc', $result['message']);
        self::assertNotNull($result['channel']['last_delivered_at']);
        self::assertNull($result['channel']['last_error']);
        self::assertSame('visador-abc', FakeAlertHttpClient::body()['topic']);
        self::assertStringContainsString('Testalarm', (string) FakeAlertHttpClient::body()['title']);
    }

    public function testFailedTestAlarmNamesTheCauseAndStaysVisible(): void
    {
        $this->login($this->createUser());
        $channel = $this->create(['type' => 'telegram', 'bot_token' => self::BOT_TOKEN, 'chat_id' => '42']);
        FakeAlertHttpClient::answer(new MockResponse('{"ok":false,"description":"Bad Request: chat not found"}', ['http_code' => 400]));

        $result = $this->json('POST', '/api/stations/visador/alert-channels/'.$channel['id'].'/test');
        $this->assertStatus(502);
        self::assertStringContainsString('Chat-ID', $result['error']['message']);
        self::assertStringNotContainsString(self::BOT_TOKEN, (string) $this->client->getResponse()->getContent());
        $row = $this->json('GET', '/api/stations/visador/alert-channels')['channels'][0];
        self::assertStringContainsString('Chat-ID', $row['last_error']);
        self::assertNotNull($row['last_failed_at']);
    }

    public function testChannelCanBeSwitchedOffAndRemoved(): void
    {
        $this->login($this->createUser());
        $channel = $this->create(['type' => 'ntfy', 'topic' => 'visador-abc']);

        self::assertFalse($this->json('PATCH', '/api/stations/visador/alert-channels/'.$channel['id'], ['enabled' => false])['enabled']);
        $this->json('DELETE', '/api/stations/visador/alert-channels/'.$channel['id']);
        $this->assertStatus(200);
        self::assertSame([], $this->json('GET', '/api/stations/visador/alert-channels')['channels']);
    }

    public function testOnlyTheStationAdminReachesTheChannels(): void
    {
        $this->login($this->createUser());
        $channel = $this->create(['type' => 'ntfy', 'topic' => 'visador-abc']);
        $this->createStation('wismar', 'wismar.fm');
        $this->json('PATCH', '/api/stations/wismar/alert-channels/'.$channel['id'], ['enabled' => false]);
        $this->assertStatus(404, 'Kanal eines anderen Senders');

        $member = $this->createUser('redaktion@example.org', false);
        $station = $this->em()->getRepository(\App\Stations\Domain\Station::class)->findOneBy(['slug' => 'visador']);
        self::assertNotNull($station);
        $this->addMember($member, $station, Membership::ROLE_STATION_TEAM);
        $this->login($member);
        $this->json('GET', '/api/stations/visador/alert-channels');
        $this->assertStatus(403);
    }
}
