<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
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
        self::assertMatchesRegularExpression('~https://app\.radio\.localhost/invite#[a-f0-9]{64}~', (string) $mail->getTextBody());
    }

    public function testAcceptCreatesAccountWithMembership(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');

        $info = $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $token]);
        self::assertSame('Visador Radio', $info['station']);
        self::assertSame('Sender-Team', $info['role_label']);
        $me = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(201);
        self::assertSame([['station' => 'visador', 'station_name' => 'Visador Radio', 'role' => 'station_team']], $me['memberships']);

        $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(404);
    }

    /** Zwei Sender laden dieselbe Person ein, bevor sie ein Konto hat; keine Einladung geht verloren (Issue 193). */
    public function testAcceptTakesAllOpenInvitationsOfTheAddress(): void
    {
        $token = $this->inviteToTwoStations();
        $me = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(201);
        self::assertFalse($me['is_operator']);
        self::assertEqualsCanonicalizing(['luebeck' => 'station_admin', 'visador' => 'station_team'], array_column($me['memberships'], 'role', 'station'));
        self::assertSame($me, $this->json('GET', '/api/me'));
        self::assertSame(0, $this->em()->getRepository(Invitation::class)->count(['email' => 'neu@example.org', 'acceptedAt' => null]));
    }

    public function testExpiredInvitationsStayBehind(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.invitation_ttl_hours', 1, null);
        $this->login($this->createUser());
        $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $clock->modify('+61 minutes');
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'luebeck']);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');
        $me = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        self::assertSame(['luebeck'], array_column($me['memberships'], 'station'));
    }

    /** Das Konto entstand auf anderem Weg, etwa bei der Ersteinrichtung: Die Anmeldung löst offene Einladungen ein. */
    public function testSigningInTakesOpenInvitationsAndKeepsTheSession(): void
    {
        $token = $this->inviteToTwoStations();
        $this->em()->persist(new Invitation(str_repeat('a', 64), 'neu@example.org', null, 'operator', null, new \DateTimeImmutable('+1 day'), new \DateTimeImmutable()));
        $this->createUser('neu@example.org', false);

        $body = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(409);
        self::assertStringContainsString('Melde dich damit an, dann gilt auch diese Einladung.', $body['error']['message']);

        $me = $this->json('POST', '/api/login', ['email' => 'neu@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(200);
        self::assertTrue($me['is_operator']);
        self::assertEqualsCanonicalizing(['luebeck' => 'station_admin', 'visador' => 'station_team'], array_column($me['memberships'], 'role', 'station'));
        self::assertSame($me, $this->json('GET', '/api/me'));
        $this->assertStatus(200);
    }

    /** Beim selben Sender gilt die Einladung, die angenommen wird; eine bestehende Rolle ändert eine Einladung nicht. */
    public function testTwoInvitationsToOneStationGiveOneMembership(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_admin', 'station' => 'visador']);
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');
        $me = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(201);
        self::assertSame(['station_team'], array_column($me['memberships'], 'role'));
    }

    /** Lädt neu@example.org zu Visador Radio und Radio Lübeck ein und gibt das Token der Einladung zu Visador Radio zurück. */
    private function inviteToTwoStations(): string
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_admin', 'station' => 'luebeck']);
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');

        return $token;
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
        $body = $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'operator']);
        $this->assertStatus(201);
        self::assertStringContainsString('1 Stunden', $body['message']);
        self::assertStringContainsString('Der Link gilt 1 Stunden', $this->mailText());
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => 'neu@example.org']);
        self::assertNotNull($invitation);
        self::assertEquals($clock->now()->modify('+1 hour'), $invitation->expiresAt());
        $token = $this->mailToken('/invite#');

        $clock->modify('+61 minutes');
        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $token]);
        $this->assertStatus(404);
    }

    /** Das Token steht im Fragment des Links und geht als Kopfzeile an die API, damit es in keinem Zugriffsprotokoll landet (Issue 71). */
    public function testTokenTravelsInAHeaderAndOldLinksKeepWorking(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'operator']);
        $this->assertStatus(201);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');

        $missing = $this->json('GET', '/api/invitation');
        $this->assertStatus(404);
        self::assertStringContainsString('unvollständig', $missing['error']['message']);
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => 'kein-token']);
        $this->assertStatus(404);

        // Links aus älteren Mails tragen das Token im Pfad; die Oberfläche ruft dafür weiter die alte Adresse auf.
        $old = $this->json('GET', '/api/invitations/'.$token);
        $this->assertStatus(200);
        self::assertSame('neu@example.org', $old['email']);
    }

    /** Issue 197: Wer einlädt, sieht, wer noch nicht angenommen hat. */
    public function testOpenInvitationsAreListedForThoseWhoMayInvite(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $station = $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $operator = $this->createUser();
        $this->login($operator);
        $this->invite('fremd@example.org', 'luebeck');
        $this->invite('angenommen@example.org');
        $this->em()->getRepository(Invitation::class)->findOneBy(['email' => 'angenommen@example.org'])?->accept($clock->now());
        $this->em()->flush();
        $this->invite('alt@example.org');
        $clock->modify('+169 hours');
        $this->login($operator);
        $this->invite('neu@example.org', role: 'station_admin');

        $open = $this->json('GET', '/api/invitations?station=visador')['invitations'];
        $this->assertStatus(200);
        self::assertSame(['neu@example.org', 'alt@example.org'], array_column($open, 'email'), 'Die neueste zuerst, angenommene und fremde fehlen.');
        self::assertSame([false, true], array_column($open, 'expired'));
        unset($open[0]['id']);
        self::assertSame([
            'email' => 'neu@example.org', 'role' => 'station_admin', 'role_label' => 'Sender-Admin', 'invited_by' => 'Test Betrieb',
            'created_at' => $clock->now()->format(\DATE_ATOM), 'expires_at' => $clock->now()->modify('+168 hours')->format(\DATE_ATOM), 'expired' => false,
        ], $open[0]);
        self::assertSame([], $this->json('GET', '/api/invitations')['invitations'], 'Ohne Sender: Einladungen in den Betrieb.');

        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->fresh($station), Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('GET', '/api/invitations?station=visador');
        $this->assertStatus(403);
        $this->json('GET', '/api/invitations');
        $this->assertStatus(403);
        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitations?station=visador');
        $this->assertStatus(401);
    }

    public function testRevokedInvitationIsUseless(): void
    {
        $this->createStation();
        $this->login($this->createUser());
        $token = $this->invite('vertippt@example.org');
        $id = $this->openIds()[0];

        $this->json('DELETE', '/api/invitations/'.$id);
        $this->assertStatus(204);
        self::assertSame([], $this->openIds());
        self::assertSame(1, $this->audited('invitation.revoked', ['email' => 'vertippt@example.org', 'role' => 'station_team']));
        $gone = $this->json('DELETE', '/api/invitations/'.$id);
        $this->assertStatus(404);
        self::assertStringContainsString('schon angenommen oder zurückgezogen', $gone['error']['message']);
        $this->json('POST', '/api/invitations/keine-kennung/resend');
        $this->assertStatus(404);

        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $token]);
        $this->assertStatus(404);
    }

    /** Der neue Link ersetzt den alten: Sonst bliebe nach dem Zurückziehen ein zweiter Link gültig. */
    public function testResendingSendsANewLinkAndEndsTheOldOne(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->createStation();
        $operator = $this->createUser();
        $this->login($operator);
        $old = $this->invite('neu@example.org', role: 'station_admin');
        $clock->modify('+169 hours');
        $this->login($operator);

        $body = $this->json('POST', '/api/invitations/'.$this->openIds()[0].'/resend');
        $this->assertStatus(201);
        self::assertStringContainsString('neu@example.org eine Einladung geschickt', $body['message']);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        $new = $this->mailToken('/invite#');
        self::assertCount(1, $this->openIds());
        self::assertSame(1, $this->audited('invitation.resent', ['email' => 'neu@example.org', 'role' => 'station_admin']));

        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $old]);
        $this->assertStatus(404);
        $info = $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $new]);
        self::assertSame(['Sender-Admin', $clock->now()->modify('+168 hours')->format(\DATE_ATOM)], [$info['role_label'], $info['expires_at']]);
    }

    public function testInvitingAgainReplacesTheOpenInvitationOfTheStation(): void
    {
        $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->login($this->createUser());
        $elsewhere = $this->invite('neu@example.org', 'luebeck');
        $admin = $this->invite('neu@example.org', role: 'station_admin');
        $this->invite('neu@example.org', role: 'station_team');
        self::assertCount(1, $this->openIds());

        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $admin]);
        $this->assertStatus(404, 'Der Link mit der alten Rolle gilt nicht mehr.');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $elsewhere]);
        $this->assertStatus(200, 'Einladungen anderer Sender bleiben.');
    }

    /** Fremde Einladungen sehen aus wie keine; auch ihre Adresse verrät die Antwort nicht. */
    public function testOnlyThoseWhoMayInviteCanResendAndRevoke(): void
    {
        $station = $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->login($this->createUser());
        $this->invite('fremd@example.org', 'luebeck');
        $this->json('POST', '/api/invitations', ['email' => 'betreiber@example.org', 'role' => 'operator']);
        $this->invite('eigen@example.org');
        $foreign = [...$this->openIds('luebeck'), ...$this->openIds(null)];
        self::assertCount(2, $foreign);

        $admin = $this->createUser('admin@example.org', false);
        $this->addMember($admin, $this->fresh($station), Membership::ROLE_STATION_ADMIN);
        $this->login($admin);
        foreach ($foreign as $id) {
            foreach ([['DELETE', ''], ['POST', '/resend']] as [$method, $action]) {
                $body = $this->json($method, '/api/invitations/'.$id.$action);
                $this->assertStatus(404);
                self::assertStringNotContainsString('luebeck', $body['error']['message']);
            }
        }
        $this->json('DELETE', '/api/invitations/'.$this->openIds()[0]);
        $this->assertStatus(204);
        self::assertSame(2, $this->em()->getRepository(Invitation::class)->count(['acceptedAt' => null]));

        $this->client->request('POST', '/api/logout');
        $this->json('POST', '/api/invitations/'.$foreign[0].'/resend');
        $this->assertStatus(401);
        $this->json('DELETE', '/api/invitations/'.$foreign[0]);
        $this->assertStatus(401);
    }

    /** Lädt ein und gibt das Token aus der Mail zurück. */
    private function invite(string $email, string $station = 'visador', string $role = 'station_team'): string
    {
        $this->json('POST', '/api/invitations', ['email' => $email, 'role' => $role, 'station' => $station]);
        $this->assertStatus(201);

        return $this->mailToken('/invite#');
    }

    /** @return list<string> */
    private function openIds(?string $station = 'visador'): array
    {
        $body = $this->json('GET', '/api/invitations'.($station !== null ? '?station='.$station : ''));
        $this->assertStatus(200);

        return array_column($body['invitations'], 'id');
    }

    /** @param array<string, string> $data */
    private function audited(string $action, array $data): int
    {
        return \count(array_filter(
            $this->em()->getRepository(AuditEvent::class)->findBy(['action' => $action]),
            static fn (AuditEvent $e): bool => array_intersect_assoc($data, $e->data()) === $data,
        ));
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
