<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\RecorderReport;
use App\Recordings\Application\RecorderStatus;
use App\Recordings\Application\RecordingCheck;
use App\Recordings\Application\RecordingHealth;
use App\Recordings\Application\RecordingMonitor;
use App\Recordings\Application\RecordingPlan;
use App\Recordings\Application\RecordingStore;
use App\Recordings\Application\StationRecordingReport;
use App\Recordings\Domain\RecordingAlert;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\MockClock;

/** Mails an die Betreiber, wenn ein eingeschalteter Mitschnitt steht. */
final class RecordingCheckTest extends ApiTestCase
{
    use RecordingDirectory;

    private MockClock $clock;
    private RecordingStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-24T12:00:00Z');
        $this->store = new RecordingStore($this->directory);
        $this->createUser('zweite@example.org');
        $this->createUser('betrieb@example.org');
        $this->createUser('sender@example.org', false);
    }

    private function station(string $slug, string $name): Station
    {
        $station = $this->createStation($slug, $name);
        $station->configureRecording(true, null, null);
        $station->touch($this->clock->now()->modify('-1 day'));
        $this->em()->flush();

        return $station;
    }

    /** Ton bis jetzt. */
    private function record(Station $station, int $seconds = 60): void
    {
        $writer = $this->store->create($station->id()->toRfc4122(), 'mp3', ($this->clock->now()->getTimestamp() - $seconds) * 1000);
        for ($i = 0; $i < $seconds; ++$i) {
            $writer->append('x', 1000);
        }
        $writer->flush();
        $writer->close();
    }

    private function health(): RecordingHealth
    {
        $settings = $this->service(SettingsRegistry::class);
        $status = new RecorderStatus($this->directory.'/status.json', $settings);

        return new RecordingHealth($this->em(), new RecordingMonitor($status, new RecordingPlan($this->em(), $settings), $settings), $this->store, $settings);
    }

    private function check(): ?string
    {
        return (new RecordingCheck($this->em(), $this->service(Mailer::class), $this->service(SettingsRegistry::class), $this->clock, $this->health()))->run();
    }

    /** @param array<string, array{Station, string, ?string}> $states */
    private function report(array $states): void
    {
        $stations = [];
        foreach ($states as [$station, $state, $message]) {
            $stations[$station->id()->toRfc4122()] = new StationRecordingReport($state, 'mp3', '/x/mp3', $this->clock->now(), $message);
        }
        (new RecorderStatus($this->directory.'/status.json', $this->service(SettingsRegistry::class)))->write(new RecorderReport($this->clock->now(), false, 1, $stations));
    }

    public function testStalledRecordingIsReportedOnceAndRemindedLater(): void
    {
        $station = $this->station('visador', 'Visador');
        $this->record($station);
        self::assertNull($this->check());

        $this->clock->sleep(14 * 60);
        self::assertNull($this->check(), 'Vor Ablauf der Frist kommt keine Mail.');

        $this->clock->sleep(60);
        $this->report(['a' => [$station, 'waiting', 'Icecast kennt den Stream „mp3“ gerade nicht.']]);
        self::assertSame(RecordingAlert::STALLED, $this->check());
        self::assertEmailCount(1);
        self::assertEmailHeaderSame(self::getMailerMessage(0) ?? throw new \LogicException(), 'Subject', 'Der Mitschnitt von Visador steht');
        $mail = $this->mailText();
        self::assertStringContainsString('Visador: Icecast kennt den Stream „mp3“ gerade nicht.', $mail);
        self::assertStringContainsString('24.12.2026 um 13:00 Uhr', $mail);
        self::assertStringContainsString('alle 24 Stunden', $mail);
        self::assertSame(['betrieb@example.org', 'zweite@example.org'], $this->em()->getRepository(RecordingAlert::class)->findOneBy([])?->recipients());

        $this->clock->sleep(23 * 3600);
        self::assertNull($this->check());
        $this->clock->sleep(3600);
        self::assertSame(RecordingAlert::STALLED, $this->check());
    }

    public function testMissingServiceIsNamedAsTheReason(): void
    {
        $this->record($this->station('visador', 'Visador'));
        $this->clock->sleep(20 * 60);
        self::assertSame(RecordingAlert::STALLED, $this->check());
        self::assertStringContainsString('Dienst „recorder“', $this->mailText());
    }

    public function testAnotherStationIsReportedAtOnce(): void
    {
        $first = $this->station('visador', 'Visador');
        $second = $this->station('wismar', 'Wismar FM');
        $this->record($first);
        $this->clock->sleep(10 * 60);
        $this->record($second);
        $this->clock->sleep(6 * 60);
        self::assertSame(RecordingAlert::STALLED, $this->check());
        self::assertStringNotContainsString('Wismar FM', $this->mailText());

        $this->clock->sleep(10 * 60);
        self::assertSame(RecordingAlert::STALLED, $this->check(), 'Der zweite Sender steht erst seit der ersten Mail zu lange.');
        $mail = $this->mailText(1);
        self::assertStringContainsString('Visador:', $mail);
        self::assertStringContainsString('Wismar FM:', $mail);
        self::assertNull($this->check());
    }

    public function testAllClearNeedsNewSoundFromEveryStation(): void
    {
        $station = $this->station('visador', 'Visador');
        $this->record($station);
        $this->clock->sleep(20 * 60);
        self::assertSame(RecordingAlert::STALLED, $this->check());

        $station = $this->fresh($station);
        $station->touch($this->clock->now());
        $this->em()->flush();
        self::assertNull($this->check(), 'Ein geänderter Sender allein ist keine Entwarnung.');

        $this->clock->sleep(300);
        $this->record($station);
        self::assertSame(RecordingAlert::RECOVERED, $this->check());
        self::assertStringContainsString('Entwarnung', $this->mailText(1));
        self::assertNull($this->check());
    }

    public function testFullDiskIsReportedAtTheNextCheck(): void
    {
        $station = $this->station('visador', 'Visador');
        $this->record($station);
        $this->report(['a' => [$station, 'paused', 'Auf der Platte des Servers ist zu wenig Platz.']]);
        self::assertSame(RecordingAlert::STALLED, $this->check());
        self::assertStringContainsString('zu wenig Platz', $this->mailText());
    }

    public function testSwitchedOffStationsNeverRaiseAnAlarm(): void
    {
        $this->createStation('visador');
        $this->clock->sleep(86400);
        self::assertNull($this->check());
        self::assertNull($this->health()->summary($this->clock->now()));
        self::assertEmailCount(0);
    }

    public function testFreshlySwitchedOnStationGetsTheFullTime(): void
    {
        $station = $this->station('visador', 'Visador');
        $station->touch($this->clock->now());
        $this->em()->flush();
        $this->clock->sleep(10 * 60);
        self::assertNull($this->check());
        self::assertSame('ok', $this->health()->summary($this->clock->now())['state'] ?? null);

        $this->clock->sleep(5 * 60);
        self::assertSame('error', $this->health()->summary($this->clock->now())['state'] ?? null);
        self::assertSame(RecordingAlert::STALLED, $this->check());
        self::assertStringContainsString('noch kein Ton', $this->mailText());
    }

    public function testLimitFollowsTheSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.recording_silent_minutes', 2, null);
        $this->record($this->station('visador', 'Visador'));
        $this->clock->sleep(120);
        self::assertSame(RecordingAlert::STALLED, $this->check());
    }
}
