<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Shared\Presentation\LinkToken;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class LoginLinkTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testTheLinkFromTheServerLogsInOnce(): void
    {
        $this->createUser();
        $token = $this->token($this->runCommand(['email' => ' Betrieb@Example.org ']));
        self::assertSame(0, (int) $this->service(Connection::class)->fetchOne('SELECT count(*) FROM login_links WHERE token_hash = ?', [$token]), 'Gespeichert ist nur die Prüfsumme.');

        $me = $this->redeem($token);
        $this->assertStatus(200);
        self::assertSame('betrieb@example.org', $me['email']);
        $this->json('GET', '/api/me');
        $this->assertStatus(200);
        $events = $this->em()->getRepository(AuditEvent::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);
        self::assertSame(['login_link.created', 'auth.login'], array_map(static fn (AuditEvent $e): string => $e->action(), $events));
        self::assertSame(['method' => 'link'], $events[1]->data());
        self::assertStringNotContainsString($token, json_encode($events[0]->data(), \JSON_THROW_ON_ERROR));

        $this->client->getCookieJar()->clear();
        $body = $this->redeem($token);
        $this->assertStatus(410);
        self::assertSame('login_link_used', $body['error']['code']);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
    }

    public function testTheLinkExpiresAsConfigured(): void
    {
        $clock = new MockClock('2026-12-24 12:00:00');
        Clock::set($clock);
        $this->createUser();
        $this->service(SettingsRegistry::class)->set('auth.login_link_ttl_minutes', 10, null);
        $first = $this->runCommand(['email' => 'betrieb@example.org']);
        self::assertStringContainsString('10 Minuten', $first->getDisplay());
        $longer = $this->token($this->runCommand(['email' => 'betrieb@example.org', '--minutes' => '30']));
        $clock->sleep(601);
        $body = $this->redeem($this->token($first));
        $this->assertStatus(410);
        self::assertSame('login_link_expired', $body['error']['code']);
        self::assertStringContainsString('app:login-link', $body['error']['message']);
        $this->redeem($longer);
        $this->assertStatus(200);
    }

    public function testUnknownAndIncompleteLinks(): void
    {
        $this->createUser();
        $body = $this->redeem(str_repeat('a', 64));
        $this->assertStatus(404);
        self::assertStringContainsString('ganz kopiert', $body['error']['message']);
        $this->redeem('kurz');
        $this->assertStatus(404);
        $this->service(SettingsRegistry::class)->set('auth.login_attempts', 3, null);
        $this->redeem(str_repeat('b', 64));
        $this->redeem(str_repeat('c', 64));
        $token = $this->token($this->runCommand(['email' => 'betrieb@example.org']));
        $this->redeem($token);
        $this->assertStatus(200, 'Unter der Grenze zählt der richtige Link.');
    }

    public function testTooManyWrongLinksBlockTheAddress(): void
    {
        $this->createUser();
        $this->service(SettingsRegistry::class)->set('auth.login_attempts', 3, null);
        foreach (['a', 'b', 'c'] as $letter) {
            $this->redeem(str_repeat($letter, 64));
            $this->assertStatus(404);
        }
        $this->redeem(str_repeat('d', 64));
        $this->assertStatus(429);
    }

    public function testTheCommandExplainsMistakes(): void
    {
        $this->createUser();
        $unknown = $this->runCommand(['email' => 'niemand@example.org'], Command::FAILURE);
        self::assertStringContainsString('niemand@example.org', $unknown->getDisplay());
        self::assertStringContainsString('Schreibweise', $unknown->getDisplay());
        foreach (['0', 'bald', '999999'] as $minutes) {
            $wrong = $this->runCommand(['email' => 'betrieb@example.org', '--minutes' => $minutes], Command::INVALID);
            self::assertStringContainsString('zwischen 5 und 10080', $wrong->getDisplay());
        }
        self::assertSame(0, (int) $this->service(Connection::class)->fetchOne('SELECT count(*) FROM login_links'));
    }

    /** @param array<string, string> $input */
    private function runCommand(array $input, int $expected = Command::SUCCESS): CommandTester
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('Kernel fehlt.'));
        $tester = new CommandTester($application->find('app:login-link'));
        self::assertSame($expected, $tester->execute($input), $tester->getDisplay());

        return $tester;
    }

    private function token(CommandTester $tester): string
    {
        if (preg_match('~^https://app\.radio\.localhost/login/link#([a-f0-9]{64})\r?$~m', $tester->getDisplay(), $m) !== 1) {
            self::fail('Die Ausgabe enthält keinen Anmeldelink: '.$tester->getDisplay());
        }

        return $m[1];
    }

    private function redeem(string $token): mixed
    {
        return $this->json('POST', '/api/login/link', null, [LinkToken::HEADER => $token]);
    }
}
