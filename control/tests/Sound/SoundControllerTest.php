<?php

declare(strict_types=1);

namespace App\Tests\Sound;

use App\Accounts\Domain\Membership;
use App\Live\Domain\ListenerSample;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Sound\Application\SoundAgentException;
use App\Sound\Application\SoundParameters;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeSoundAgent;

final class SoundControllerTest extends ApiTestCase
{
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSoundAgent::reset();
        $this->station = $this->createStation('wismar', 'wismar.fm');
    }

    public function testTeamReadsButCannotChange(): void
    {
        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($team);

        $body = $this->json('GET', '/api/stations/wismar/sound');
        $this->assertStatus(200);
        self::assertFalse($body['sound']['can_edit']);
        self::assertFalse($body['sound']['enabled']);
        self::assertSame(SoundParameters::initialPreset(), $body['sound']['draft_preset']);
        self::assertNotEmpty($body['parameters']['parameters']);

        $this->json('GET', '/api/stations/wismar/sound/meters');
        $this->assertStatus(200);

        foreach ([['PUT', '/draft', ['preset' => 'gentle']], ['POST', '/apply', null], ['POST', '/discard', null], ['POST', '/preview', ['action' => 'start']], ['GET', '/preview/stream', null]] as [$method, $path, $payload]) {
            $body = $this->json($method, '/api/stations/wismar/sound'.$path, $payload);
            $this->assertStatus(403);
            self::assertSame('forbidden', $body['error']['code']);
        }
        self::assertSame([['meters', 'wismar', null]], FakeSoundAgent::$calls);

        $this->createStation('fremd', 'Fremder Sender');
        $this->json('GET', '/api/stations/fremd/sound');
        $this->assertStatus(404);
    }

    public function testDraftValidatesAndGoesToTheEncoder(): void
    {
        $this->login($this->createUser());

        $body = $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => ['input_gain' => 99]]);
        $this->assertStatus(422);
        self::assertArrayHasKey('input_gain', $body['error']['fields']);
        self::assertSame([], FakeSoundAgent::$calls, 'Ein ungültiger Wert erreicht den Encoder nicht.');

        $body = $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => ['input_gain' => 3, 'eq_enabled' => true]]);
        $this->assertStatus(200);
        self::assertEquals(3.0, $body['sound']['draft']['input_gain']);
        self::assertTrue($body['sound']['pending_draft']);
        self::assertSame('custom', $body['sound']['draft_preset']);
        self::assertNull($body['notice']);
        [$call, $slug, $payload] = FakeSoundAgent::call(0);
        self::assertSame(['apply', 'wismar'], [$call, $slug]);
        self::assertSame(3.0, $payload['draft']['input_gain']);
        self::assertSame(0.0, $payload['on_air']['input_gain'], 'Auf Sendung bleibt alles, bis übernommen wird.');

        $body = $this->json('PUT', '/api/stations/wismar/sound/draft', ['preset' => 'limiter_only']);
        $this->assertStatus(200);
        self::assertSame('limiter_only', $body['sound']['draft_preset']);

        $body = $this->json('PUT', '/api/stations/wismar/sound/draft', ['preset' => 'gibtsnicht']);
        $this->assertStatus(422);
        $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => []]);
        $this->assertStatus(422);
    }

    public function testApplyMovesDraftOnAirWithAuditAndDiscardResets(): void
    {
        $this->login($this->createUser());
        $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => ['input_gain' => -2.5]]);

        $body = $this->json('POST', '/api/stations/wismar/sound/apply');
        $this->assertStatus(200);
        self::assertEquals(-2.5, $body['sound']['on_air']['input_gain']);
        self::assertFalse($body['sound']['pending_draft']);
        self::assertSame('Test Betrieb', $body['sound']['applied_by']);
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'sound.applied']);
        self::assertNotNull($event);
        self::assertSame(['input_gain'], $event->data()['changed']);

        $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => ['input_gain' => 5]]);
        $body = $this->json('POST', '/api/stations/wismar/sound/discard');
        $this->assertStatus(200);
        self::assertEquals(-2.5, $body['sound']['draft']['input_gain']);
        self::assertFalse($body['sound']['pending_draft']);
    }

    public function testEncoderDownKeepsValuesAndSaysSo(): void
    {
        $this->login($this->createUser());
        FakeSoundAgent::$failure = SoundAgentException::unreachable('Verbindung abgelehnt');

        $body = $this->json('PUT', '/api/stations/wismar/sound/draft', ['values' => ['input_gain' => 1]]);
        $this->assertStatus(200);
        self::assertEquals(1.0, $body['sound']['draft']['input_gain']);
        self::assertStringContainsString('mit dem nächsten Abgleich', $body['notice']);

        $body = $this->json('GET', '/api/stations/wismar/sound/meters');
        $this->assertStatus(503);
        self::assertSame('encoder_unreachable', $body['error']['code']);
        self::assertStringContainsString('Versuche es gleich noch einmal', $body['error']['message']);

        FakeSoundAgent::$failure = new SoundAgentException(409, 'not_running', 'Liquidsoap für wismar läuft gerade nicht.');
        $body = $this->json('POST', '/api/stations/wismar/sound/preview', ['action' => 'start']);
        $this->assertStatus(409);
        self::assertSame('not_running', $body['error']['code']);
    }

    public function testPreviewActionsAndStreamCap(): void
    {
        $this->login($this->createUser());
        $this->service(SettingsRegistry::class)->set('sound.preview_max_seconds', 120, null);

        $body = $this->json('POST', '/api/stations/wismar/sound/preview', ['action' => 'kaputt']);
        $this->assertStatus(422);
        $body = $this->json('POST', '/api/stations/wismar/sound/preview', ['action' => 'processed']);
        $this->assertStatus(200);
        self::assertTrue($body['preview']['active']);

        $this->client->request('GET', '/api/stations/wismar/sound/preview/stream');
        $content = $this->client->getInternalResponse()->getContent();
        $this->assertStatus(200);
        self::assertSame('audio/mpeg', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('ID3mp3-daten', $content);
        self::assertContains(['stream', 'wismar', 120], FakeSoundAgent::$calls);

        FakeSoundAgent::$preview = ['active' => false, 'clients' => 0, 'processed' => true];
        $body = $this->json('GET', '/api/stations/wismar/sound/preview/stream');
        $this->assertStatus(409);
        self::assertSame('preview_not_running', $body['error']['code']);
    }

    public function testSwitchNowAndPlannedWithCancel(): void
    {
        $this->login($this->createUser());

        $body = $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => true, 'mode' => 'now']);
        $this->assertStatus(200);
        self::assertTrue($body['sound']['enabled']);
        self::assertTrue(FakeSoundAgent::call(0)[2]['active']);
        self::assertNotNull($this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'sound.enabled']));

        $body = $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => true, 'mode' => 'now']);
        $this->assertStatus(409);
        self::assertSame('already_in_state', $body['error']['code']);

        $at = (new \DateTimeImmutable('+2 hours'))->format(\DATE_ATOM);
        $body = $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => false, 'mode' => 'at', 'run_at' => $at]);
        $this->assertStatus(201);
        self::assertSame('at', $body['sound']['plan']['mode']);
        self::assertTrue($body['sound']['enabled'], 'Geplant heißt: noch nicht umgestellt.');

        $body = $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => false, 'mode' => 'no_listeners', 'window_end' => (new \DateTimeImmutable('+3 hours'))->format(\DATE_ATOM), 'on_deadline' => 'cancel']);
        $this->assertStatus(201);
        self::assertSame('no_listeners', $body['sound']['plan']['mode']);
        self::assertSame('cancel', $body['sound']['plan']['on_deadline']);

        $body = $this->json('DELETE', '/api/stations/wismar/sound/plan');
        $this->assertStatus(200);
        self::assertNull($body['sound']['plan']);
        $this->json('DELETE', '/api/stations/wismar/sound/plan');
        $this->assertStatus(404);
    }

    public function testPlanningValidatesTimesAgainstTheSettings(): void
    {
        $this->login($this->createUser());
        $this->service(SettingsRegistry::class)->set('planning.max_window_hours', 2, null);

        $cases = [
            [['enabled' => true, 'mode' => 'at', 'run_at' => (new \DateTimeImmutable('-1 hour'))->format(\DATE_ATOM)], 422, 'run_at'],
            [['enabled' => true, 'mode' => 'at', 'run_at' => (new \DateTimeImmutable('+3 hours'))->format(\DATE_ATOM)], 422, 'run_at'],
            [['enabled' => true, 'mode' => 'at', 'run_at' => 'morgen früh'], 422, 'run_at'],
            [['enabled' => true, 'mode' => 'no_listeners'], 422, 'window_end'],
            [['mode' => 'now'], 422, 'enabled'],
        ];
        foreach ($cases as [$payload, $status, $field]) {
            $body = $this->json('POST', '/api/stations/wismar/sound/switch', $payload);
            $this->assertStatus($status);
            self::assertArrayHasKey($field, $body['error']['fields'], json_encode($payload, \JSON_THROW_ON_ERROR));
        }
        $body = $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => true, 'mode' => 'quietest', 'window_end' => (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM)]);
        $this->assertStatus(409);
        self::assertSame('no_history', $body['error']['code']);
    }

    public function testSuggestionNeedsHistory(): void
    {
        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $to = rawurlencode((new \DateTimeImmutable('+6 hours'))->format(\DATE_ATOM));

        $body = $this->json('GET', '/api/stations/wismar/sound/plan/suggestion?to='.$to);
        $this->assertStatus(200);
        self::assertNull($body['suggestion']);

        $this->em()->persist(new ListenerSample($this->station, new \DateTimeImmutable('-1 day +2 hours'), 4));
        $this->em()->flush();
        $body = $this->json('GET', '/api/stations/wismar/sound/plan/suggestion?to='.$to);
        $this->assertStatus(200);
        self::assertEquals(4, $body['suggestion']['expected_listeners']);
        self::assertSame('all_days', $body['suggestion']['basis']);

        $this->json('POST', '/api/stations/wismar/sound/switch', ['enabled' => true, 'mode' => 'now']);
        $this->assertStatus(403);
    }
}
