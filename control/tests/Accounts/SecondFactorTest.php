<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Application\Totp;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\SoftwareAuthenticator;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** Zweiter Faktor (Issue 175): einrichten, anmelden, Wiederherstellungscodes, Pflicht für Betreiber. */
final class SecondFactorTest extends ApiTestCase
{
    private const PASSWORD = 'ein langes Passwort';

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-25 12:00:00');
        Clock::set($this->clock);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testLoginAsksForTheCodeOnceTheSecondFactorIsActive(): void
    {
        $this->login($this->createUser());
        [$secret, $codes] = $this->enable();
        self::assertCount(10, $codes);
        $stored = (string) $this->service(Connection::class)->fetchOne("SELECT secret_encrypted || recovery_codes::text FROM second_factors");
        self::assertStringNotContainsString($secret, $stored);
        self::assertStringNotContainsString($codes[0], $stored);
        self::assertSame(['enabled' => true, 'recovery_codes_left' => 10, 'setup_required' => false], $this->json('GET', '/api/me')['second_factor']);

        $this->client->getCookieJar()->clear();
        $body = $this->submit();
        $this->assertStatus(401);
        self::assertSame('second_factor_required', $body['error']['code']);
        $this->json('GET', '/api/me');
        $this->assertStatus(401, 'Mit dem Passwort allein entsteht keine Sitzung.');

        $this->clock->sleep(30);
        $body = $this->submit(chunk_split($this->code($secret), 3, ' '));
        $this->assertStatus(200);
        self::assertSame('betrieb@example.org', $body['email']);
        $this->json('GET', '/api/me');
        $this->assertStatus(200);
        self::assertSame(['method' => 'password', 'second_factor' => 'code'], $this->lastEvent('auth.login')->data());
    }

    public function testWrongPasswordNeverMentionsTheSecondFactor(): void
    {
        $this->login($this->createUser());
        $this->enable();
        $this->client->getCookieJar()->clear();
        $body = $this->submit('000000', 'falsch');
        $this->assertStatus(401);
        self::assertSame('invalid_credentials', $body['error']['code']);
    }

    public function testACodeWorksOnlyOnce(): void
    {
        $this->login($this->createUser());
        [$secret] = $this->enable();
        $this->client->getCookieJar()->clear();
        $body = $this->submit($this->code($secret));
        $this->assertStatus(401, 'Der Code vom Einrichten ist verbraucht.');
        self::assertSame('second_factor_rejected', $body['error']['code']);
        self::assertStringContainsString('nächsten Code', $body['error']['message']);
        $this->clock->sleep(30);
        $this->submit($this->code($secret));
        $this->assertStatus(200);
        $this->client->getCookieJar()->clear();
        $this->submit($this->code($secret));
        $this->assertStatus(401);
    }

    public function testRecoveryCodeReplacesTheAppOnce(): void
    {
        $this->login($this->createUser());
        [, $codes] = $this->enable();
        $this->client->getCookieJar()->clear();
        $me = $this->submit(strtoupper(str_replace('-', ' ', $codes[3])));
        $this->assertStatus(200);
        self::assertSame(9, $me['second_factor']['recovery_codes_left']);
        self::assertSame(['method' => 'password', 'second_factor' => 'recovery_code'], $this->lastEvent('auth.login')->data());
        $this->client->getCookieJar()->clear();
        $this->submit($codes[3]);
        $this->assertStatus(401);
        $this->submit($codes[4]);
        $this->assertStatus(200);
    }

    public function testWrongCodesBlockTheAccountAsConfigured(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.second_factor_attempts', 3, null);
        $this->login($this->createUser());
        [$secret] = $this->enable();
        $this->client->getCookieJar()->clear();
        $this->clock->sleep(30);
        $wrong = $this->code($secret) === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 3; ++$i) {
            $this->submit($wrong);
            $this->assertStatus(401);
        }
        $body = $this->submit($this->code($secret));
        $this->assertStatus(429);
        self::assertStringContainsString('15 Minuten', $body['error']['message']);
    }

    public function testSetupNeedsThePasswordAndAMatchingCode(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/account/second-factor/begin', ['current_password' => 'falsch']);
        $this->assertStatus(422);
        self::assertArrayHasKey('current_password', $body['error']['fields']);

        $body = $this->json('POST', '/api/account/second-factor', ['code' => '123456']);
        $this->assertStatus(409);
        self::assertSame('second_factor_setup_expired', $body['error']['code']);

        $begin = $this->json('POST', '/api/account/second-factor/begin', ['current_password' => self::PASSWORD]);
        $this->assertStatus(200);
        self::assertStringStartsWith('otpauth://totp/', $begin['uri']);
        $wrong = $this->code($begin['secret']) === '000000' ? '111111' : '000000';
        $body = $this->json('POST', '/api/account/second-factor', ['code' => $wrong]);
        $this->assertStatus(422);
        self::assertStringContainsString('Uhrzeit', $body['error']['fields']['code']);
        self::assertFalse($this->json('GET', '/api/me')['second_factor']['enabled']);

        $this->json('POST', '/api/account/second-factor', ['code' => $this->code($begin['secret'])]);
        $this->assertStatus(201, 'Nach einem Tippfehler gilt derselbe Schlüssel weiter.');
        $this->json('POST', '/api/account/second-factor/begin', ['current_password' => self::PASSWORD]);
        $this->assertStatus(409);
    }

    public function testSetupExpiresAsConfigured(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.second_factor_setup_minutes', 5, null);
        $this->login($this->createUser());
        $begin = $this->json('POST', '/api/account/second-factor/begin', ['current_password' => self::PASSWORD]);
        $this->clock->sleep(301);
        $this->json('POST', '/api/account/second-factor', ['code' => $this->code($begin['secret'])]);
        $this->assertStatus(409);
    }

    public function testRecoveryCodesCanBeRenewed(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.recovery_code_count', 5, null);
        $this->login($this->createUser());
        [, $old] = $this->enable();
        self::assertCount(5, $old);
        $body = $this->json('POST', '/api/account/second-factor/recovery-codes', ['current_password' => self::PASSWORD]);
        $this->assertStatus(200);
        self::assertCount(5, $body['recovery_codes']);
        self::assertSame([], array_intersect($old, $body['recovery_codes']));
        $this->client->getCookieJar()->clear();
        $this->submit($old[0]);
        $this->assertStatus(401);
        $this->submit($body['recovery_codes'][0]);
        $this->assertStatus(200);
    }

    public function testSecondFactorCanBeSwitchedOffWithThePassword(): void
    {
        $this->login($this->createUser());
        $this->enable();
        $this->json('POST', '/api/account/second-factor/disable', ['current_password' => 'falsch']);
        $this->assertStatus(422);
        $this->json('POST', '/api/account/second-factor/disable', ['current_password' => self::PASSWORD]);
        $this->assertStatus(200);
        $this->client->getCookieJar()->clear();
        $this->submit();
        $this->assertStatus(200);
        $actions = array_map(static fn (AuditEvent $e): string => $e->action(), $this->em()->getRepository(AuditEvent::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']));
        self::assertContains('second_factor.enabled', $actions);
        self::assertContains('second_factor.disabled', $actions);
    }

    public function testOperatorsMustSetItUpWhenTheSettingDemandsIt(): void
    {
        $operator = $this->createUser();
        $this->login($operator);
        $this->json('GET', '/api/stations');
        $this->assertStatus(200);
        $this->service(SettingsRegistry::class)->set('auth.operators_need_second_factor', true, null);

        $body = $this->json('GET', '/api/stations');
        $this->assertStatus(403);
        self::assertSame('second_factor_setup_required', $body['error']['code']);
        self::assertTrue($this->json('GET', '/api/me')['second_factor']['setup_required']);
        $this->assertStatus(200, 'Das eigene Konto bleibt erreichbar.');
        $this->json('GET', '/api/passkeys');
        $this->assertStatus(200);

        $this->enable();
        self::assertFalse($this->json('GET', '/api/me')['second_factor']['setup_required']);
        $this->json('GET', '/api/stations');
        $this->assertStatus(200);
    }

    public function testTheObligationLeavesOtherAccountsAlone(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.operators_need_second_factor', true, null);
        $this->createUser();
        $this->login($this->createUser('team@example.org', false));
        $this->json('GET', '/api/stations');
        $this->assertStatus(200);
        self::assertFalse($this->json('GET', '/api/me')['second_factor']['setup_required']);
    }

    public function testAPasskeyCountsAsSecondFactor(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.operators_need_second_factor', true, null);
        $this->login($this->createUser());
        $device = new SoftwareAuthenticator();
        $options = $this->json('POST', '/api/passkeys/options');
        $this->json('POST', '/api/passkeys', ['name' => 'Telefon', 'credential' => $device->create($options)]);
        $this->assertStatus(201);
        $this->client->getCookieJar()->clear();
        $options = $this->json('POST', '/api/login/passkey/options');
        $me = $this->json('POST', '/api/login/passkey', ['credential' => $device->get($options)]);
        $this->assertStatus(200);
        self::assertFalse($me['second_factor']['setup_required']);
        $this->json('GET', '/api/stations');
        $this->assertStatus(200);
    }

    /** @return array{string, list<string>} Schlüssel und Wiederherstellungscodes */
    private function enable(): array
    {
        $begin = $this->json('POST', '/api/account/second-factor/begin', ['current_password' => self::PASSWORD]);
        $this->assertStatus(200);
        $body = $this->json('POST', '/api/account/second-factor', ['code' => $this->code($begin['secret'])]);
        $this->assertStatus(201);

        return [$begin['secret'], $body['recovery_codes']];
    }

    private function code(string $secret): string
    {
        return Totp::code($secret, Totp::step($this->clock->now()->getTimestamp()));
    }

    private function submit(?string $code = null, string $password = self::PASSWORD): mixed
    {
        return $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => $password] + ($code !== null ? ['code' => $code] : []));
    }

    private function lastEvent(string $action): AuditEvent
    {
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => $action], ['createdAt' => 'DESC', 'id' => 'DESC']);
        self::assertInstanceOf(AuditEvent::class, $event);

        return $event;
    }
}
