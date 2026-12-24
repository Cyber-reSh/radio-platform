<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Application\PasswordResetLinks;
use App\Accounts\Application\Totp;
use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Alerts\Application\SourceDownCheck;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Kontenliste für den Betreiber (Issue 175): ansehen, sperren, zweiten Faktor zurücksetzen. */
final class AccountListTest extends ApiTestCase
{
    private const PASSWORD = 'ein langes Passwort';

    public function testListShowsStationsRolesAndSecurity(): void
    {
        $operator = $this->createUser();
        $member = $this->createUser('team@example.org', false, name: 'Anna Team');
        $this->addMember($member, $this->createStation(), Membership::ROLE_STATION_ADMIN);
        $this->login($operator);
        $body = $this->json('GET', '/api/accounts');
        $this->assertStatus(200);
        self::assertSame(['team@example.org', 'betrieb@example.org'], array_column($body['accounts'], 'email'), 'Sortiert nach Name.');
        $row = $body['accounts'][0];
        self::assertSame([['station' => 'visador', 'station_name' => 'Visador Radio', 'role' => 'station_admin']], $row['memberships']);
        self::assertFalse($row['is_operator']);
        self::assertNull($row['last_login_at']);
        self::assertNull($row['locked_at']);
        self::assertFalse($row['second_factor']);
        self::assertSame(0, $row['passkeys']);
        self::assertTrue($body['accounts'][1]['is_self']);
    }

    public function testOnlyOperatorsReachTheList(): void
    {
        $this->createUser();
        $member = $this->createUser('team@example.org', false);
        $this->login($member);
        $this->json('GET', '/api/accounts');
        $this->assertStatus(403);
        $this->json('POST', '/api/accounts/'.$member->id()->toRfc4122().'/lock');
        $this->assertStatus(403);
    }

    public function testLockEndsTheSessionAndRefusesEveryLogin(): void
    {
        $operator = $this->createUser();
        $member = $this->createUser('team@example.org', false);
        $this->json('POST', '/api/login', ['email' => 'team@example.org', 'password' => self::PASSWORD]);
        $session = $this->client->getCookieJar()->all()[0];
        $this->switchTo($operator);
        $row = $this->json('POST', $this->path($member, 'lock'));
        $this->assertStatus(200);
        self::assertNotNull($row['locked_at']);

        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($session);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
        $body = $this->json('POST', '/api/login', ['email' => 'team@example.org', 'password' => 'falsch']);
        self::assertSame('invalid_credentials', $body['error']['code'], 'Die Sperre erfährt nur, wer das Passwort kennt.');
        $body = $this->json('POST', '/api/login', ['email' => 'team@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(403);
        self::assertSame('account_locked', $body['error']['code']);

        $this->service(PasswordResetLinks::class)->send('team@example.org');
        self::assertEmailCount(0);

        $this->switchTo($operator);
        $this->json('POST', $this->path($member, 'unlock'));
        $this->assertStatus(200);
        $this->client->getCookieJar()->clear();
        $this->json('POST', '/api/login', ['email' => 'team@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(200);
        $actions = array_map(static fn (AuditEvent $e): string => $e->action(), $this->em()->getRepository(AuditEvent::class)->findAll());
        self::assertContains('account.locked', $actions);
        self::assertContains('account.unlocked', $actions);
    }

    public function testOwnAccountCannotBeLocked(): void
    {
        $operator = $this->createUser();
        $this->login($operator);
        $body = $this->json('POST', $this->path($operator, 'lock'));
        $this->assertStatus(409);
        self::assertStringContainsString('eigenes Konto', $body['error']['message']);
        $this->json('POST', '/api/accounts/gibt-es-nicht/lock');
        $this->assertStatus(404);
    }

    public function testLockedAdminGetsNoAlarms(): void
    {
        $operator = $this->createUser();
        $member = $this->createUser('team@example.org', false);
        $station = $this->createStation();
        $this->addMember($member, $station, Membership::ROLE_STATION_ADMIN);
        self::assertSame(['team@example.org'], $this->service(SourceDownCheck::class)->recipients($station));
        $this->login($operator);
        $this->json('POST', $this->path($member, 'lock'));
        self::assertSame([], $this->service(SourceDownCheck::class)->recipients($this->fresh($station)));
    }

    public function testSecondFactorCanBeReset(): void
    {
        $operator = $this->createUser();
        $member = $this->createUser('team@example.org', false);
        $this->login($member);
        $begin = $this->json('POST', '/api/account/second-factor/begin', ['current_password' => self::PASSWORD]);
        $this->json('POST', '/api/account/second-factor', ['code' => Totp::code($begin['secret'], Totp::step(time()))]);
        $this->assertStatus(201);
        $this->switchTo($operator);
        self::assertContains(true, array_column($this->json('GET', '/api/accounts')['accounts'], 'second_factor'));
        $row = $this->json('POST', $this->path($member, 'second-factor/reset'));
        $this->assertStatus(200);
        self::assertFalse($row['second_factor']);
        $this->json('POST', $this->path($member, 'second-factor/reset'));
        $this->assertStatus(409);
        $this->client->getCookieJar()->clear();
        $this->json('POST', '/api/login', ['email' => 'team@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(200);
    }

    public function testServerCommandUnlocksOnDemand(): void
    {
        $operator = $this->createUser();
        $other = $this->createUser('zweiter@example.org');
        $this->login($operator);
        $this->json('POST', $this->path($other, 'lock'));
        $command = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:login-link'));
        self::assertSame(1, $command->execute(['email' => 'zweiter@example.org']));
        self::assertStringContainsString('--unlock', $command->getDisplay());
        self::assertSame(0, $command->execute(['email' => 'zweiter@example.org', '--unlock' => true]));
        self::assertFalse($this->fresh($other)->isLocked());
    }

    private function path(User $user, string $action): string
    {
        return '/api/accounts/'.$user->id()->toRfc4122().'/'.$action;
    }

    private function switchTo(User $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->login($this->fresh($user));
    }
}
