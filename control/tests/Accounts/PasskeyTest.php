<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Application\RelyingParty;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\SoftwareAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class PasskeyTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAPasskeyLogsIntoItsAccountWithoutAPassword(): void
    {
        $user = $this->createUser();
        $this->createUser('andere@example.org', false, name: 'Andere Person');
        $device = $this->register($user, 'Laptop');
        $this->logout();

        $me = $this->loginWith($device);
        $this->assertStatus(200);
        self::assertSame('betrieb@example.org', $me['email']);
        $this->json('GET', '/api/me');
        $this->assertStatus(200, 'Die Sitzung gilt.');

        $passkeys = $this->json('GET', '/api/passkeys')['passkeys'];
        self::assertSame(['Laptop'], array_column($passkeys, 'name'));
        self::assertNotNull($passkeys[0]['last_used_at']);
        self::assertNotNull($this->fresh($user)->lastLoginAt());
        $logins = $this->em()->getRepository(AuditEvent::class)->findBy(['action' => 'auth.login']);
        self::assertSame([['method' => 'passkey']], array_map(static fn (AuditEvent $e): array => $e->data(), $logins));
    }

    public function testPasswordLoginStaysAvailableAndNamesItsMethod(): void
    {
        $user = $this->createUser();
        $this->register($user);
        $this->logout();
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(200);
        $logins = $this->em()->getRepository(AuditEvent::class)->findBy(['action' => 'auth.login']);
        self::assertSame([['method' => 'password']], array_map(static fn (AuditEvent $e): array => $e->data(), $logins));
    }

    public function testTheOptionsAskForADiscoverableVerifiedPasskey(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.passkey_timeout_seconds', 90, null);
        $user = $this->createUser();
        $this->login($user);
        $options = $this->json('POST', '/api/passkeys/options');
        $this->assertStatus(200);
        self::assertSame('app.radio.localhost', $options['rp']['id']);
        self::assertSame($user->id()->toBinary(), SoftwareAuthenticator::decode($options['user']['id']));
        self::assertSame('betrieb@example.org', $options['user']['name']);
        self::assertSame('Test Betrieb', $options['user']['displayName']);
        self::assertSame('required', $options['authenticatorSelection']['residentKey']);
        self::assertSame('required', $options['authenticatorSelection']['userVerification']);
        self::assertSame('none', $options['attestation']);
        self::assertSame(90_000, $options['timeout']);
        self::assertGreaterThanOrEqual(32, \strlen(SoftwareAuthenticator::decode($options['challenge'])));

        $this->logout();
        $login = $this->json('POST', '/api/login/passkey/options');
        $this->assertStatus(200);
        self::assertSame(['app.radio.localhost', 'required', 90_000], [$login['rpId'], $login['userVerification'], $login['timeout']]);
        // Wer sich anmelden will, nennt kein Konto; die Antwort verrät deshalb auch keine Passkeys.
        self::assertSame([], $login['allowCredentials'] ?? []);
    }

    /** @return iterable<string, array{\Closure(SoftwareAuthenticator): void}> */
    public static function forgeries(): iterable
    {
        yield 'andere Seite' => [static function (SoftwareAuthenticator $d): void { $d->origin = 'https://app.radio.localhost.example.org'; }];
        yield 'Unterseite' => [static function (SoftwareAuthenticator $d): void { $d->origin = 'https://fremd.app.radio.localhost'; }];
        yield 'ohne TLS' => [static function (SoftwareAuthenticator $d): void { $d->origin = 'http://app.radio.localhost'; }];
        yield 'fremder Schlüssel' => [static function (SoftwareAuthenticator $d): void { $d->forgeKey(); }];
        yield 'ohne Prüfung der Person' => [static function (SoftwareAuthenticator $d): void { $d->userVerified = false; }];
        yield 'fremdes Konto' => [static function (SoftwareAuthenticator $d): void { $d->userHandle = str_repeat('x', 16); }];
        yield 'ohne Konto' => [static function (SoftwareAuthenticator $d): void { $d->userHandle = ''; }];
        yield 'unbekannter Passkey' => [static function (SoftwareAuthenticator $d): void { $d->credentialId = random_bytes(32); }];
    }

    /** @param \Closure(SoftwareAuthenticator): void $forge */
    #[DataProvider('forgeries')]
    public function testForgedAnswersAreRejected(\Closure $forge): void
    {
        $device = $this->register($this->createUser());
        $this->logout();
        $forge($device);
        $body = $this->loginWith($device);
        $this->assertStatus(401);
        self::assertSame('passkey_rejected', $body['error']['code']);
        self::assertStringContainsString('Passwort', $body['error']['message']);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
    }

    public function testACopiedPasskeyIsNoticedByItsCounter(): void
    {
        $device = $this->register($this->createUser());
        $this->logout();
        $device->counter = 5;
        $this->loginWith($device);
        $this->assertStatus(200);
        $this->logout();
        $device->counter = 4;
        $this->loginWith($device);
        $this->assertStatus(401);
    }

    public function testAnAnswerCountsOnlyOnce(): void
    {
        $device = $this->register($this->createUser());
        $this->logout();
        $answer = $device->get($this->json('POST', '/api/login/passkey/options'));
        $this->json('POST', '/api/login/passkey', ['credential' => $answer]);
        $this->assertStatus(200);
        $this->logout();
        $body = $this->json('POST', '/api/login/passkey', ['credential' => $answer]);
        $this->assertStatus(409);
        self::assertSame('passkey_expired', $body['error']['code']);
        self::assertStringContainsString('noch einmal', $body['error']['message']);
    }

    public function testAnAnswerAfterTheTimeoutIsRejected(): void
    {
        $clock = new MockClock('2026-12-24 12:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.passkey_timeout_seconds', 60, null);
        $device = $this->register($this->createUser());
        $this->logout();
        $answer = $device->get($this->json('POST', '/api/login/passkey/options'));
        $clock->sleep(61);
        $body = $this->json('POST', '/api/login/passkey', ['credential' => $answer]);
        $this->assertStatus(409);
        self::assertSame('passkey_expired', $body['error']['code']);
    }

    public function testBrokenInputIsExplained(): void
    {
        $user = $this->createUser();
        $this->login($user);
        $this->json('POST', '/api/passkeys/options');
        $body = $this->json('POST', '/api/passkeys', ['name' => 'Laptop', 'credential' => ['id' => 'x']]);
        $this->assertStatus(422);
        self::assertSame('passkey_rejected', $body['error']['code']);
        $this->json('POST', '/api/passkeys/options');
        $this->json('POST', '/api/passkeys', ['name' => 'Laptop']);
        $this->assertStatus(422);
        $this->logout();
        // Die Antwort einer Anmeldung taugt nicht zum Einrichten und umgekehrt.
        $this->json('POST', '/api/login/passkey/options');
        $this->json('POST', '/api/login/passkey', ['credential' => 'kaputt']);
        $this->assertStatus(401);
    }

    public function testTooManyFailuresBlockTheAddress(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.login_attempts', 3, null);
        $device = $this->register($this->createUser());
        $this->logout();
        $answer = $device->get($this->json('POST', '/api/login/passkey/options'));
        $device->forgeKey();
        for ($i = 0; $i < 3; ++$i) {
            $this->loginWith($device);
            $this->assertStatus(401);
        }
        foreach (['/api/login/passkey/options' => null, '/api/login/passkey' => ['credential' => $answer]] as $path => $input) {
            $body = $this->json('POST', $path, $input);
            $this->assertStatus(429);
            self::assertSame('too_many_attempts', $body['error']['code']);
        }
    }

    public function testASecondRegistrationOfTheSameDeviceIsExplained(): void
    {
        $user = $this->createUser();
        $device = $this->register($user, 'Laptop');
        $options = $this->json('POST', '/api/passkeys/options');
        self::assertSame([SoftwareAuthenticator::encode($device->credentialId)], array_column($options['excludeCredentials'], 'id'));
        $body = $this->json('POST', '/api/passkeys', ['name' => 'Laptop', 'credential' => $device->create($options)]);
        $this->assertStatus(409);
        self::assertSame('passkey_exists', $body['error']['code']);
    }

    public function testTheNumberOfPasskeysFollowsTheSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.passkey_limit', 1, null);
        $user = $this->createUser();
        $this->register($user);
        $body = $this->json('POST', '/api/passkeys/options');
        $this->assertStatus(409);
        self::assertSame('passkey_limit', $body['error']['code']);
        self::assertStringContainsString('1 Passkey', $body['error']['message']);
    }

    public function testRenameAndRemove(): void
    {
        $user = $this->createUser();
        $device = $this->register($user, 'Laptop');
        $id = $this->json('GET', '/api/passkeys')['passkeys'][0]['id'];
        $renamed = $this->json('PATCH', '/api/passkeys/'.$id, ['name' => 'Büro-Laptop']);
        $this->assertStatus(200);
        self::assertSame('Büro-Laptop', $renamed['name']);
        $this->json('PATCH', '/api/passkeys/'.$id, ['name' => ' ']);
        $this->assertStatus(422);
        $this->json('DELETE', '/api/passkeys/'.$id);
        $this->assertStatus(204);
        self::assertSame([], $this->json('GET', '/api/passkeys')['passkeys']);
        self::assertSame(
            ['passkey.added', 'passkey.renamed', 'passkey.removed'],
            array_map(static fn (AuditEvent $e): string => $e->action(), $this->em()->getRepository(AuditEvent::class)->findBy(['subjectType' => 'user'], ['createdAt' => 'ASC', 'id' => 'ASC'])),
        );
        $this->logout();
        $this->loginWith($device);
        $this->assertStatus(401, 'Ein entfernter Passkey meldet niemanden mehr an.');
    }

    public function testPasskeysOfOthersStayOutOfReach(): void
    {
        $this->register($this->createUser(), 'Laptop');
        $id = $this->json('GET', '/api/passkeys')['passkeys'][0]['id'];
        $other = $this->createUser('andere@example.org');
        $this->login($other);
        self::assertSame([], $this->json('GET', '/api/passkeys')['passkeys']);
        foreach ([['PATCH', ['name' => 'Meiner']], ['DELETE', null]] as [$method, $body]) {
            $this->json($method, '/api/passkeys/'.$id, $body);
            $this->assertStatus(404);
        }
        $this->json('DELETE', '/api/passkeys/keine-kennung');
        $this->assertStatus(404);
    }

    public function testManagingPasskeysNeedsALogin(): void
    {
        $this->createUser();
        foreach ([['GET', ''], ['POST', '/options'], ['POST', ''], ['PATCH', '/x'], ['DELETE', '/x']] as [$method, $path]) {
            $this->json($method, '/api/passkeys'.$path);
            $this->assertStatus(401, $method.$path);
        }
    }

    public function testTheOriginOfAnotherAddressIsUsed(): void
    {
        $default = new RelyingParty($this->service(\App\Shared\Application\PlatformConfig::class), '');
        self::assertSame(['app.radio.localhost', 'https://app.radio.localhost'], [$default->id, $default->origin]);
        $other = new RelyingParty($this->service(\App\Shared\Application\PlatformConfig::class), 'http://localhost:5180/');
        self::assertSame(['localhost', 'http://localhost:5180'], [$other->id, $other->origin]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PASSKEY_ORIGIN');
        new RelyingParty($this->service(\App\Shared\Application\PlatformConfig::class), 'app.example.org');
    }

    private function register(User $user, string $name = 'Gerät'): SoftwareAuthenticator
    {
        $this->login($user);
        $device = new SoftwareAuthenticator();
        $created = $this->json('POST', '/api/passkeys', ['name' => $name, 'credential' => $device->create($this->json('POST', '/api/passkeys/options'))]);
        $this->assertStatus(201);
        self::assertSame($name, $created['name']);
        self::assertArrayNotHasKey('record', $created);

        return $device;
    }

    private function loginWith(SoftwareAuthenticator $device): mixed
    {
        return $this->json('POST', '/api/login/passkey', ['credential' => $device->get($this->json('POST', '/api/login/passkey/options'))]);
    }

    private function logout(): void
    {
        $this->json('POST', '/api/logout');
        $this->client->getCookieJar()->clear();
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
    }
}
