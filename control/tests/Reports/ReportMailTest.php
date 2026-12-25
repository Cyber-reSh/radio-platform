<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Reports\Application\MediaReport;
use App\Reports\Application\ReportMailPlanner;
use App\Reports\Application\ReportMailSender;
use App\Reports\Domain\ReportMail;
use App\Reports\Domain\ReportMailPlan;
use App\Reports\Domain\ReportRecipient;
use App\Reports\Domain\ReportShare;
use App\Reports\Infrastructure\SendReportMailHandler;
use App\Reports\Infrastructure\SendReportMailMessage;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use App\Stations\Domain\Station;
use App\Stats\Application\PeriodCloser;
use App\Tests\Support\ApiTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/** Monatliche Mediadaten per Mail (Issue 181): ein abgeschlossener Monat, eine Mail je Empfänger. */
final class ReportMailTest extends ApiTestCase
{
    use ReportFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testClosedMonthSendsOneMailPerRecipient(): void
    {
        $this->planned(['werbung@autohaus.example', 'kontakt@moebel.example']);

        $this->at('2026-12-10 07:59:00');
        self::assertSame(0, $this->round());
        $this->at('2026-12-10 08:00:00');
        self::assertSame(2, $this->round());
        self::assertSame(['kontakt@moebel.example', 'werbung@autohaus.example'], $this->mailedTo());

        // Jeder weitere Lauf, auch nach einem Neustart des Workers, verschickt nichts mehr.
        $this->at('2026-12-10 09:30:00');
        self::assertSame(0, $this->round());
        $this->at('2026-12-31 23:00:00');
        self::assertSame(0, $this->round());
    }

    public function testMailCarriesFiguresAndAWorkingLink(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.mail_figures', ['peak_concurrent', 'sessions'], null);
        $this->planned(['werbung@autohaus.example']);
        $this->at('2026-12-10 08:00:00');
        $this->round();

        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('Mediadaten November 2026: Visador Radio', $mail->getSubject());
        $text = $this->mailText();
        self::assertMatchesRegularExpression('~Gleichzeitige Hörer in der Spitze: \d+.*\n.*Sitzungen: \d+~s', $text, 'Kennzahlen aus der Einstellung, in ihrer Reihenfolge');
        self::assertStringNotContainsString('Hörstunden:', $text);
        self::assertStringContainsString('Der Link gilt bis 09.01.2027, 08:00 Uhr.', $text);

        $report = $this->json('GET', '/api/shared', null, ['X-Link-Token' => $this->mailToken('/shared#')]);
        $this->assertStatus(200);
        self::assertSame('2026-11', $report['period']);
    }

    /** Einzelne Hörer gibt es nur mit vollständigem Zugriffsprotokoll; ohne Wert bleibt die Zeile weg. */
    public function testFiguresWithoutAValueAreLeftOut(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.mail_figures', ['day', 'sessions'], null);
        $this->planned(['werbung@autohaus.example']);
        $this->em()->getConnection()->executeStatement("UPDATE stats_report_versions SET figures = jsonb_set(figures::jsonb, '{totals,listeners}', '{}')");
        $this->em()->clear();
        $this->at('2026-12-10 08:00:00');
        $this->round();
        $text = $this->mailText();
        self::assertStringContainsString('Sitzungen:', $text);
        self::assertStringNotContainsString('Einzelne Hörer', $text);
    }

    /** Der Monat ist am Versandtag noch offen: Die Mail wartet auf den Abschluss. */
    public function testMailWaitsForTheClosedMonth(): void
    {
        $this->planned(['werbung@autohaus.example'], closed: false);
        $this->at('2026-12-10 08:00:00');
        self::assertSame(0, $this->round());

        $this->service(PeriodCloser::class)->closeDue();
        self::assertSame(1, $this->round());
    }

    public function testNothingIsMadeUpForDatesBeforeTheStart(): void
    {
        $this->planned(['werbung@autohaus.example']);
        $this->at('2026-12-11 10:00:00');
        $this->em()->persist(new ReportRecipient($this->fresh($this->station), 'neu@moebel.example', 'betrieb@example.org', Clock::get()->now()));
        $this->em()->flush();
        self::assertSame(1, $this->round());
        self::assertSame(['werbung@autohaus.example'], $this->mailedTo(), 'Wer nach dem Versandtag dazukommt, bekommt den nächsten Monat.');
    }

    public function testOffMeansOff(): void
    {
        $this->planned(['werbung@autohaus.example'], active: false);
        $this->at('2026-12-10 08:00:00');
        self::assertSame(0, $this->round());
    }

    public function testFailedMailIsRepeatedAndGivesUp(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('reports.mail_retries', 1, null);
        $settings->set('reports.mail_retry_minutes', 30, null);
        $this->planned(['werbung@autohaus.example']);
        $this->at('2026-12-10 08:00:00');
        self::assertSame(1, $this->failingRound());
        self::assertSame(1, $this->mail()->failures());
        self::assertSame(0, $this->em()->getRepository(ReportShare::class)->count([]), 'Ohne Mail kein Freigabelink');

        $this->at('2026-12-10 08:29:00');
        self::assertSame(0, $this->round(), 'Die Wartezeit gilt');
        $this->at('2026-12-10 08:30:00');
        self::assertSame(1, $this->failingRound());
        $this->at('2026-12-10 12:00:00');
        self::assertSame(0, $this->round(), 'Danach ist Schluss');
        self::assertNull($this->mail()->sentAt());
    }

    /** Eine Mail, die vor einer Pause liegen blieb, geht danach nicht mehr mit alten Zahlen raus. */
    public function testPauseDropsMailsThatNeverArrived(): void
    {
        $this->planned(['werbung@autohaus.example']);
        $this->at('2026-12-10 08:00:00');
        self::assertSame(1, $this->failingRound());

        $plan = $this->em()->getRepository(ReportMailPlan::class)->findOneBy([]);
        self::assertInstanceOf(ReportMailPlan::class, $plan);
        $plan->change(false, 10, Clock::get()->now());
        $this->em()->flush();
        $this->at('2026-12-20 12:00:00');
        self::assertSame(0, $this->round(), 'In der Pause geht nichts raus');
        $plan = $this->em()->getRepository(ReportMailPlan::class)->findOneBy([]);
        self::assertInstanceOf(ReportMailPlan::class, $plan);
        $plan->change(true, 10, Clock::get()->now());
        $this->em()->flush();
        $this->at('2026-12-20 12:30:00');
        self::assertSame(0, $this->round());
        self::assertSame([], $this->mailedTo());
    }

    /** Der Auftrag kommt doppelt an, etwa weil der Worker vor dem Quittieren neu startete. */
    public function testRepeatedOrderSendsNoSecondMail(): void
    {
        $this->planned(['werbung@autohaus.example']);
        $this->at('2026-12-10 08:00:00');
        $this->round();
        $order = new SendReportMailMessage($this->mail()->id()->toRfc4122());
        $this->service(SendReportMailHandler::class)($order);
        self::assertCount(1, $this->mailedTo());
    }

    /** @param list<string> $emails */
    private function planned(array $emails, bool $active = true, bool $closed = true): void
    {
        $this->seedSessions($this->station);
        if ($closed) {
            $this->at('2026-12-09 12:00:00');
            $this->service(PeriodCloser::class)->closeDue();
        }
        $start = new \DateTimeImmutable('2026-11-20 12:00:00');
        $plan = new ReportMailPlan($this->station, 10);
        $plan->change($active, 10, $start);
        $this->em()->persist($plan);
        foreach ($emails as $email) {
            $this->em()->persist(new ReportRecipient($this->station, $email, 'betrieb@example.org', $start));
        }
        $this->em()->flush();
    }

    /** Ein Lauf der Planung samt Warteschlange; gibt die Zahl der Aufträge zurück. */
    private function round(): int
    {
        $ordered = $this->service(ReportMailPlanner::class)->run();
        self::assertSame($ordered, $this->runQueue());

        return $ordered;
    }

    /** Ein Lauf, bei dem der Mailserver jede Mail ablehnt. */
    private function failingRound(): int
    {
        $mailer = new Mailer(new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('Connection refused');
            }
        }, new NullLogger(), $this->service(SettingsRegistry::class));
        $sender = new ReportMailSender($this->em(), $this->service(PeriodCloser::class), $this->service(MediaReport::class), $mailer, $this->service(SettingsRegistry::class), $this->service(PlatformConfig::class), Clock::get());
        $handler = new SendReportMailHandler($this->em(), $sender, $this->service(SettingsRegistry::class), new NullLogger(), Clock::get());
        $ordered = $this->service(ReportMailPlanner::class)->run();
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        foreach ($queue->get() as $envelope) {
            $order = $envelope->getMessage();
            self::assertInstanceOf(SendReportMailMessage::class, $order);
            $handler($order);
            $queue->ack($envelope);
        }

        return $ordered;
    }

    private function mail(): ReportMail
    {
        $this->em()->clear();
        $mail = $this->em()->getRepository(ReportMail::class)->findOneBy([]);
        self::assertInstanceOf(ReportMail::class, $mail);

        return $mail;
    }

    /** @return list<string> */
    private function mailedTo(): array
    {
        $to = [];
        foreach (self::getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            $to[] = $mail->getTo()[0]->getAddress();
        }
        sort($to);

        return $to;
    }
}
