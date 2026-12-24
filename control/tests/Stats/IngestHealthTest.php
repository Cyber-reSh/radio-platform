<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Accounts\Domain\User;
use App\Live\Domain\ListenerSample;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Stations\Domain\Station;
use App\Stats\Application\IngestBatches;
use App\Stats\Application\IngestCheck;
use App\Stats\Application\IngestHealth;
use App\Stats\Application\IngestReport;
use App\Stats\Application\IngestTokens;
use App\Stats\Domain\IngestAlert;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/** Ankunft der Hörerdaten: Stand für den Leitstand, Mails an die Betreiber und gescheiterte Lieferungen. */
final class IngestHealthTest extends ApiTestCase
{
    private const ORIGIN = ['Authorization' => 'Bearer test-ingest-origin-0123456789abcdef01'];

    private MockClock $clock;
    private Station $station;
    private User $operator;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-24T12:00:00Z');
        $this->station = $this->createStation('visador');
        $this->operator = $this->createUser('betrieb@example.org');
        $this->member = $this->createUser('sender@example.org', false);
    }

    public function testDeliveriesMarkTheNodeAsAlive(): void
    {
        $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => '{"a":1}']], self::ORIGIN);
        $this->assertStatus(202);
        self::assertSame(['origin'], $this->db()->fetchFirstColumn('SELECT name FROM ingest_nodes'));

        $this->login($this->operator);
        $ingest = $this->json('GET', '/api/overview')['ingest'];
        self::assertSame(['ok', 'kommen an'], [$ingest['state'], $ingest['label']]);
        self::assertSame(['origin', 'edge-1'], array_column($ingest['nodes'], 'name'));
        self::assertNotNull($ingest['nodes'][0]['last_received_at']);
        self::assertNull($ingest['nodes'][1]['last_received_at']);

        $this->login($this->member);
        self::assertNull($this->json('GET', '/api/overview')['ingest'], 'Den Weg der Hörerdaten sehen nur Betreiber.');
    }

    public function testListenersWhoLeaveWithoutDataAreADisturbance(): void
    {
        $this->received('origin', '09:00');
        // Eine Stunde lang gehen Hörer, ohne dass eine Zeile ankommt.
        $this->samples(['09:05' => 4, '10:00' => 4, '10:59' => 3, '11:30' => 3]);
        $report = $this->health()->report($this->clock->now());
        self::assertSame([IngestReport::STATE_ERROR, 'keine Daten'], [$report->state, $report->label]);
        self::assertStringContainsString('Seit dem 24.12.2026 um 10:00 Uhr', $report->message);

        $this->service(SettingsRegistry::class)->set('alerts.ingest_silence_minutes', 90, null);
        self::assertSame(IngestReport::STATE_OK, $this->health()->report($this->clock->now())->state, 'Die Frist kommt aus der Einstellung.');
        $this->service(SettingsRegistry::class)->set('alerts.ingest_silence_minutes', 0, null);
        $this->clock->sleep(86400);
        self::assertSame(IngestReport::STATE_OK, $this->health()->report($this->clock->now())->state, '0 schaltet die Prüfung ab.');
    }

    /** Traefik schreibt eine Zeile erst am Ende der Verbindung. Wer den ganzen Tag hört, erzeugt bis dahin keine. */
    public function testListenersWhoStayAreNoDisturbance(): void
    {
        $this->received('origin', '01:00');
        $this->samples(['01:05' => 2, '06:00' => 2, '11:55' => 3]);
        self::assertSame(IngestReport::STATE_OK, $this->health()->report($this->clock->now())->state);
        self::assertNull($this->check()->run());
    }

    public function testDropsBeforeTheLastDeliveryDoNotCount(): void
    {
        $this->samples(['08:00' => 9, '08:05' => 1]);
        $this->received('origin', '08:06');
        $this->received('edge-1', '08:07');
        self::assertSame(IngestReport::STATE_OK, $this->health()->report($this->clock->now())->state);
    }

    public function testOneSilentNodeIsAHintWhileAnotherDelivers(): void
    {
        $this->received('origin', '11:59');
        $this->received('edge-1', '08:00');
        $this->samples(['09:00' => 5, '09:05' => 2]);
        $report = $this->health()->report($this->clock->now());
        self::assertSame(IngestReport::STATE_WARN, $report->state);
        self::assertStringContainsString('Vom Knoten „edge-1“ kommt nichts an', $report->message);
        self::assertSame(['ok', 'warn'], array_column($report->nodes, 'state'));
        self::assertNull($this->check()->run(), 'Die Mail geht raus, wenn gar nichts mehr ankommt.');
    }

    public function testSilenceMailsOperatorsOnceRemindsAndClears(): void
    {
        $this->received('origin', '09:00');
        $this->samples(['09:05' => 4, '10:00' => 1]);
        self::assertSame(IngestAlert::SILENT, $this->check()->run());
        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('Seit dem 24.12.2026 um 10:00 Uhr', $mail);
        self::assertStringContainsString('alle 24 Stunden', $mail);
        self::assertSame(['betrieb@example.org'], $this->em()->getRepository(IngestAlert::class)->findOneBy([])?->recipients());

        $this->clock->sleep(23 * 3600);
        self::assertNull($this->check()->run());
        $this->clock->sleep(3600);
        self::assertSame(IngestAlert::SILENT, $this->check()->run());

        $this->clock->sleep(600);
        self::assertNull($this->check()->run(), 'Ohne neue Daten gibt es keine Entwarnung.');
        $this->batches()->received('origin', $this->clock->now());
        self::assertSame(IngestAlert::RECOVERED, $this->check()->run());
        self::assertStringContainsString('kommen wieder an', $this->mailText(2));
        self::assertNull($this->check()->run());
    }

    public function testFinallyFailedDeliveryIsShownRetriedAndCounted(): void
    {
        $this->json('POST', '/api/ingest/access-log', [['node' => 'origin', 'line' => '{"a":1}'], ['node' => 'origin', 'line' => '{"a":2}']], self::ORIGIN);
        $id = (string) $this->db()->fetchOne('SELECT id FROM ingest_batches');

        $this->failDelivery($id, 0);
        self::assertNull($this->db()->fetchOne('SELECT failed_at FROM ingest_batches'), 'Solange Wiederholungen folgen, gilt sie als wartend.');
        $this->failDelivery($id, 3);
        self::assertNotNull($this->db()->fetchOne('SELECT failed_at FROM ingest_batches'));

        $this->login($this->operator);
        $ingest = $this->json('GET', '/api/overview')['ingest'];
        self::assertSame(['warn', 1], [$ingest['state'], $ingest['retryable']]);
        self::assertStringContainsString('1 Lieferung mit 2 Zeilen fehlt in der Statistik', $ingest['message']);

        $this->transport()->reset();
        self::assertSame(['queued' => 1], $this->json('POST', '/api/stats/ingest/retry'));
        $this->assertStatus(200);
        self::assertSame([$id], array_map(static fn (Envelope $e): string => $e->getMessage() instanceof ProcessIngestBatchMessage ? $e->getMessage()->batchId : '', $this->transport()->getSent()));
        self::assertNull($this->db()->fetchOne('SELECT failed_at FROM ingest_batches'));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM audit_events WHERE action = 'ingest.retried'"));
    }

    public function testRetryNeedsOperatorRights(): void
    {
        $this->login($this->member);
        $this->json('POST', '/api/stats/ingest/retry');
        $this->assertStatus(403);
    }

    public function testWaitingDeliveriesAreAHintAfterTheConfiguredTime(): void
    {
        $this->received('origin', '11:59');
        $this->batch('11:40', null);
        $report = $this->health()->report($this->clock->now());
        self::assertSame([IngestReport::STATE_WARN, 1], [$report->state, $report->retryable]);
        self::assertStringContainsString('worker', $report->message);
        $this->service(SettingsRegistry::class)->set('stats.ingest_waiting_minutes', 30, null);
        self::assertSame(IngestReport::STATE_OK, $this->health()->report($this->clock->now())->state);
    }

    /** Die Rohzeilen enthalten Adressen von Hörern. */
    public function testFailedDeliveriesAreDeletedAfterTheConfiguredDays(): void
    {
        $this->received('origin', '11:59');
        $old = $this->batch('11:00', '11:01');
        $waiting = $this->batch('10:00', null);
        $this->clock->sleep(6 * 86400);
        $this->check()->run();
        self::assertCount(2, $this->db()->fetchFirstColumn('SELECT id FROM ingest_batches'));

        $this->service(SettingsRegistry::class)->set('stats.failed_batch_days', 5, null);
        $this->check()->run();
        self::assertSame([$waiting], $this->db()->fetchFirstColumn('SELECT id FROM ingest_batches'), 'Wartende Lieferungen bleiben, auch wenn der Worker lange stand.');
        self::assertNotSame($old, $waiting);
    }

    private function failDelivery(string $batchId, int $retries): void
    {
        $envelope = new Envelope(new ProcessIngestBatchMessage($batchId), [new RedeliveryStamp($retries)]);
        $this->service(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('Probe')));
    }

    /** @param string $at Uhrzeit in UTC am 24.12.2026 */
    private function received(string $node, string $at): void
    {
        $this->batches()->received($node, new \DateTimeImmutable('2026-12-24T'.$at.':00Z'));
    }

    private function batch(string $receivedAt, ?string $failedAt): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db()->insert('ingest_batches', [
            'id' => $id, 'node' => 'origin', 'received_at' => '2026-12-24 '.$receivedAt.':00+00', 'lines' => '[]', 'line_count' => 1,
            'failed_at' => $failedAt === null ? null : '2026-12-24 '.$failedAt.':00+00',
        ]);

        return $id;
    }

    /** @param array<string, int> $listeners Uhrzeit in UTC am 24.12.2026 und Hörerzahl */
    private function samples(array $listeners): void
    {
        foreach ($listeners as $at => $count) {
            $this->em()->persist(new ListenerSample($this->station, new \DateTimeImmutable('2026-12-24T'.$at.':00Z'), $count));
        }
        $this->em()->flush();
    }

    private function batches(): IngestBatches
    {
        return new IngestBatches($this->db(), $this->service(MessageBusInterface::class), $this->service(SettingsRegistry::class), $this->clock, new NullLogger());
    }

    private function health(): IngestHealth
    {
        return new IngestHealth($this->db(), $this->service(SettingsRegistry::class), $this->service(IngestTokens::class));
    }

    private function check(): IngestCheck
    {
        return new IngestCheck($this->em(), $this->service(Mailer::class), $this->service(SettingsRegistry::class), $this->clock, $this->health(), $this->batches());
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
