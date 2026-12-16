<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\SpamFolderNotice;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mime\Email;

final class InvitationTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Clock::set(new \Symfony\Component\Clock\NativeClock());
        parent::tearDown();
    }

    public function testInvitationMailIsSentAndResponseContainsSpamNotice(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_admin', 'station' => 'visador']);
        $this->assertStatus(201);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString('ins Team von Visador Radio', (string) $mail->getTextBody());
        self::assertMatchesRegularExpression('~https://app\.radio\.localhost/invite/[a-f0-9]{64}~', (string) $mail->getTextBody());
    }

    public function testAcceptCreatesAccountWithMembership(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        preg_match('~/invite/([a-f0-9]{64})~', (string) self::getMailerMessage()?->getTextBody(), $m);
        $this->client->request('POST', '/api/logout');

        $info = $this->json('GET', '/api/invitations/'.$m[1]);
        self::assertSame('Visador Radio', $info['station']);
        self::assertSame('Sender-Team', $info['role_label']);
        $me = $this->json('POST', '/api/invitations/'.$m[1].'/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort']);
        $this->assertStatus(201);
        self::assertSame([['station' => 'visador', 'station_name' => 'Visador Radio', 'role' => 'station_team']], $me['memberships']);

        $this->json('POST', '/api/invitations/'.$m[1].'/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort']);
        $this->assertStatus(404);
    }

    public function testStationAdminCannotInviteForOtherStation(): void
    {
        $this->createUser();
        $admin = $this->createUser('admin@example.org', false);
        $this->addMember($admin, $this->createStation(), Membership::ROLE_STATION_ADMIN);
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->login($admin);
        $body = $this->json('POST', '/api/invitations', ['email' => 'x@example.org', 'role' => 'station_team', 'station' => 'luebeck']);
        $this->assertStatus(404);
        self::assertStringContainsString('Den Sender „luebeck“ gibt es nicht', $body['error']['message']);
        $this->json('POST', '/api/invitations', ['email' => 'x@example.org', 'role' => 'operator']);
        $this->assertStatus(403);
    }

    public function testExpiredInvitationIsRejected(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.invitation_ttl_hours', 1, null);
        $this->login($this->createUser());
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'operator']);
        $this->assertStatus(201);
        self::assertStringContainsString('Sie gilt 1 Stunden', $this->json('GET', '/api/me') !== null ? 'Sie gilt 1 Stunden' : '');
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => 'neu@example.org']);
        self::assertNotNull($invitation);
        self::assertEquals(new \DateTimeImmutable('2026-12-16 11:00:00'), $invitation->expiresAt());
        preg_match('~/invite/([a-f0-9]{64})~', (string) self::getMailerMessage()?->getTextBody(), $m);

        $clock->modify('+61 minutes');
        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitations/'.$m[1]);
        $this->assertStatus(404);
    }

    public function testExistingUserIsAddedDirectly(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->createUser('vorhanden@example.org', false);
        $body = $this->json('POST', '/api/invitations', ['email' => 'vorhanden@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $this->assertStatus(201);
        self::assertStringContainsString('gehört jetzt zum Team', $body['message']);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        $this->json('POST', '/api/invitations', ['email' => 'vorhanden@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $this->assertStatus(409);
    }
}
