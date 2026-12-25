<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\ResettableInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Dienst „recorder“: schneidet das Programm mit. Er holt den Stream wie ein Hörer bei Icecast ab und läuft neben dem
 * Encoder. Bleibt er stehen oder ist die Platte voll, merkt die Sendung davon nichts.
 *
 * Er allein schreibt und löscht im Volume des Mitschnitts. Fällt die Datenbank aus, gilt der zuletzt gelesene Stand.
 */
final class Recorder
{
    /** So lange wartet ein Durchlauf höchstens auf neue Daten. */
    private const WAIT_SECONDS = 1;
    /** Nach einer Pause wegen Platzmangel geht es erst mit etwas Abstand zur Grenze weiter. */
    private const RESUME_FACTOR = 1.1;
    private const DAY_MS = 86400000;

    private RecorderOptions $options;
    /** @var array<string, RecordingTarget>|null je Sender-ID; null, bis die Datenbank zum ersten Mal geantwortet hat */
    private ?array $targets = null;
    /** @var array<string, RecorderChannel> je Sender-ID */
    private array $channels = [];
    private bool $paused = false;
    private ?int $freeBytes = null;
    private int $refreshAtMs = 0;
    private int $cleanupAtMs = 0;
    /** @var \Closure(): ?int */
    private readonly \Closure $free;

    /** @param (\Closure(): ?int)|null $free freier Platz in Byte; ohne Angabe fragt der Dienst das System */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
        private readonly SettingsRegistry $settings,
        private readonly RecordingPlan $plan,
        private readonly RecordingStore $store,
        private readonly RecorderStatus $status,
        private readonly HttpClientInterface $http,
        private readonly PlatformConfig $platform,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        ?\Closure $free = null,
    ) {
        $this->free = $free ?? $store->freeBytes(...);
        $this->options = RecorderOptions::defaults($settings);
    }

    /** Läuft, bis der Container endet. */
    public function run(): never
    {
        while (true) {
            $this->tick();
        }
    }

    /** Ein Durchlauf: Abgleich und Aufräumen, wenn sie an der Reihe sind, sonst Ton schreiben. */
    public function tick(): void
    {
        if ($this->nowMs() >= $this->refreshAtMs) {
            $this->refresh();
        }
        if ($this->targets !== null && $this->nowMs() >= $this->cleanupAtMs) {
            $this->cleanUp($this->targets);
        }
        $this->dropSilentConnections();
        $this->connect();

        $open = array_filter(array_map(static fn (RecorderChannel $c) => $c->response, $this->channels));
        if ($open === []) {
            $this->clock->sleep(self::WAIT_SECONDS);

            return;
        }
        foreach ($this->http->stream($open, self::WAIT_SECONDS) as $response => $chunk) {
            $channel = $this->channels[(string) $response->getInfo('user_data')] ?? null;
            if ($channel?->response !== $response || !$this->receive($channel, $chunk) || $this->nowMs() >= $this->nextDueMs()) {
                return;
            }
        }
    }

    public function close(): void
    {
        foreach ($this->channels as $channel) {
            $channel->close();
        }
    }

    /** Liest, was mitzuschneiden ist, prüft den freien Platz und meldet den Stand. */
    private function refresh(): void
    {
        // Wie der Worker nach jeder Aufgabe: Nach einem Fehler schriebe das Protokoll sonst dauerhaft jede Kleinigkeit mit.
        if ($this->logger instanceof ResettableInterface) {
            $this->logger->reset();
        }
        try {
            $this->settings->reset();
            $this->em->clear();
            $this->options = RecorderOptions::fromSettings($this->settings);
            $this->targets = $this->plan->load();
        } catch (\Throwable $e) {
            $this->logger->warning('Der Mitschnitt kann die Datenbank nicht lesen ({reason}). Er arbeitet mit dem letzten Stand weiter und versucht es beim nächsten Abgleich erneut.', ['reason' => $e->getMessage()]);
        } finally {
            // Bis zum nächsten Abgleich braucht der Dienst keine Verbindung; eine alte wäre dann vielleicht schon getrennt.
            $this->db->close();
        }
        $this->refreshAtMs = $this->nowMs() + $this->options->refreshMs;
        $this->checkSpace();
        $this->applyTargets();
        $this->writeStatus();
    }

    private function checkSpace(): void
    {
        $this->freeBytes = ($this->free)();
        $needed = $this->options->minFreeBytes * ($this->paused ? self::RESUME_FACTOR : 1);
        $paused = $this->freeBytes !== null && $this->freeBytes < $needed;
        if ($paused !== $this->paused) {
            $this->paused = $paused;
            $this->logger->warning($paused
                ? 'Alle Mitschnitte pausieren: Auf der Platte ist weniger frei als unter „Freier Platz neben dem Mitschnitt“ eingestellt. Schaffe Platz oder kürze die Aufbewahrung.'
                : 'Auf der Platte ist wieder genug Platz, die Mitschnitte laufen weiter.');
        }
    }

    private function applyTargets(): void
    {
        $wanted = array_filter($this->targets ?? [], static fn (RecordingTarget $t): bool => $t->mount !== null);
        foreach ($this->channels as $id => $channel) {
            $target = $wanted[$id] ?? null;
            if ($target === null || $target->mount !== $channel->target->mount || $target->codec !== $channel->target->codec) {
                $channel->close();
                unset($this->channels[$id]);
            }
        }
        $now = $this->clock->now();
        foreach ($wanted as $id => $target) {
            $this->channels[$id] ??= new RecorderChannel($target,
                new StationRecordingReport(StationRecordingReport::WAITING, (string) $target->stream, (string) $target->mount, $now, 'Der Mitschnitt verbindet sich mit dem Stream.'),
                $this->store->lastEndMs($id) ?? 0);
            if ($this->paused) {
                $this->channels[$id]->close();
                $this->channels[$id]->report(StationRecordingReport::PAUSED, 'Auf der Platte des Servers ist zu wenig Platz.', $now);
            }
        }
    }

    private function connect(): void
    {
        if ($this->paused) {
            return;
        }
        $now = $this->nowMs();
        foreach ($this->channels as $id => $channel) {
            if ($channel->response !== null || $now < $channel->retryAtMs) {
                continue;
            }
            // Ohne Puffer: Der Stream endet nie, die Antwort darf sich nicht im Speicher sammeln.
            $channel->response = $this->http->request('GET', rtrim($this->platform->icecastInternalUrl, '/').$channel->target->mount, [
                'buffer' => false, 'user_data' => $id, 'max_redirects' => 0, 'timeout' => $this->options->idleMs / 1000, 'headers' => ['User-Agent' => 'radio-recorder', 'Accept-Encoding' => 'identity'],
            ]);
            $channel->recorder = new StationRecorder($this->store, $id, (string) $channel->target->codec, $this->options->timing, $channel->recordedUntilMs);
            $channel->dataAtMs = $now;
        }
    }

    /** @return bool false, wenn die Verbindung nicht mehr im laufenden Durchgang steckt und ein neuer beginnen muss */
    private function receive(RecorderChannel $channel, ChunkInterface $chunk): bool
    {
        try {
            if ($chunk->isTimeout()) {
                return false;
            }
            $status = $channel->response?->getStatusCode();
            if ($status !== 200) {
                $this->disconnect($channel, $status === 404
                    ? \sprintf('Icecast kennt den Stream „%s“ gerade nicht. Läuft der Encoder des Senders? Der Mitschnitt versucht es weiter.', $channel->target->stream)
                    : \sprintf('Icecast hat den Abruf des Streams „%s“ mit Status %d abgelehnt. Der Mitschnitt versucht es weiter.', $channel->target->stream, $status));

                return false;
            }
            $content = $chunk->getContent();
            if ($content !== '') {
                $channel->dataAtMs = $this->nowMs();
                $channel->recorder?->feed($content, $channel->dataAtMs);
                if ($channel->recorder?->isWriting() && $channel->report(StationRecordingReport::RECORDING, null, $this->clock->now())) {
                    $this->writeStatus();
                }
            }
            if ($chunk->isLast()) {
                $this->disconnect($channel, 'Icecast hat die Verbindung beendet. Der Mitschnitt verbindet sich neu.');

                return false;
            }
        } catch (RecordingFailed $e) {
            $this->logger->error($e->getMessage());
            $this->disconnect($channel, $e->getMessage());

            return false;
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Die Verbindung des Mitschnitts zu {mount} ist abgebrochen ({reason}).', ['mount' => $channel->target->mount, 'reason' => $e->getMessage()]);
            $this->disconnect($channel, 'Die Verbindung zum Stream ist abgebrochen. Der Mitschnitt verbindet sich neu.');

            return false;
        }

        return true;
    }

    private function dropSilentConnections(): void
    {
        foreach ($this->channels as $channel) {
            if ($channel->response !== null && $this->nowMs() - $channel->dataAtMs >= $this->options->idleMs) {
                $this->disconnect($channel, 'Der Stream liefert keine Daten. Der Mitschnitt verbindet sich neu.');
            }
        }
    }

    private function disconnect(RecorderChannel $channel, string $message): void
    {
        $channel->close();
        $channel->retryAtMs = $this->nowMs() + $this->options->reconnectMs;
        if ($channel->report(StationRecordingReport::WAITING, $message, $this->clock->now())) {
            $this->writeStatus();
        }
    }

    /** @param array<string, RecordingTarget> $targets */
    private function cleanUp(array $targets): void
    {
        $now = $this->nowMs();
        $this->cleanupAtMs = $now + $this->options->cleanupMs;
        foreach ($this->store->stationIds() as $id) {
            // Dateien eines Senders, den es nicht mehr gibt, bleiben bis zur Vorgabe: Er kann aus einer Sicherung zurückkommen.
            $days = $targets[$id]->days ?? $this->options->defaultDays;
            $writing = $this->channels[$id]->recorder ?? null;
            $removed = $this->store->prune($id, $now - $days * self::DAY_MS, $this->options->stationMaxBytes, $writing?->isWriting() ?? false);
            if ($removed > 0) {
                $this->logger->info('{count} Dateien des Mitschnitts entfernt, deren Aufbewahrung vorbei ist oder die über dem Speicher je Sender liegen.', ['count' => $removed, 'station' => $id]);
            }
        }
    }

    private function writeStatus(): void
    {
        $this->status->write(new RecorderReport($this->clock->now(), $this->paused, $this->freeBytes, array_map(static fn (RecorderChannel $c): StationRecordingReport => $c->report, $this->channels)));
    }

    private function nextDueMs(): int
    {
        $due = min($this->refreshAtMs, $this->targets === null ? $this->refreshAtMs : $this->cleanupAtMs);
        foreach ($this->channels as $channel) {
            $due = min($due, $channel->response === null ? ($this->paused ? $due : $channel->retryAtMs) : $channel->dataAtMs + $this->options->idleMs);
        }

        return $due;
    }

    private function nowMs(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }
}
