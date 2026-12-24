<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stats\Application\IngestBatches;
use App\Stats\Infrastructure\IngestNode;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Nimmt Zeilen des Zugriffsprotokolls von Vector an. Speichert sie nur und stellt die Verarbeitung in die
 * Warteschlange, damit die Antwort sofort kommt und Vector nicht staut.
 *
 * Eine unbrauchbare Zeile lässt die Lieferung nie scheitern: Sie wird übersprungen und im Log gezählt, die übrigen
 * Zeilen (auch die anderer Sender) zählen.
 */
final readonly class IngestController
{
    public function __construct(
        private Connection $db,
        private MessageBusInterface $bus,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private IngestBatches $batches,
    ) {
    }

    #[Route('/api/ingest/access-log', name: 'api_ingest_access_log', methods: ['POST'])]
    public function accessLog(Request $request, #[CurrentUser] IngestNode $node): JsonResponse
    {
        $maxLines = $this->settings->int('stats.ingest_max_lines');
        $maxBytes = $this->settings->int('stats.ingest_max_line_bytes');
        $raw = $request->getContent();
        if (\strlen($raw) > $maxLines * ($maxBytes + 256)) {
            throw $this->tooLarge($maxLines);
        }
        try {
            $events = json_decode($raw, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::invalid('Der Inhalt ist kein gültiges JSON. Erwartet wird ein Array von {"node": "…", "line": "…"}, wie Vector es mit dem Codec json schickt.');
        }
        if (!\is_array($events) || !array_is_list($events)) {
            throw ApiException::invalid('Erwartet wird ein Array von {"node": "…", "line": "…"}. Prüfe encoding.codec in der Konfiguration von Vector.');
        }
        if (\count($events) > $maxLines) {
            throw $this->tooLarge($maxLines);
        }

        $lines = [];
        $malformed = 0;
        $tooLong = 0;
        foreach ($events as $index => $event) {
            if (!\is_array($event) || !\is_string($event['line'] ?? null) || !\is_string($event['node'] ?? null)) {
                ++$malformed;
                continue;
            }
            if ($event['node'] !== $node->name) {
                throw ApiException::forbidden(\sprintf('Eintrag %d kommt von Knoten „%s“, das Token gehört aber zu „%s“. Setze NODE_NAME bei Vector passend zum Eintrag in INGEST_TOKENS.', $index + 1, $event['node'], $node->name));
            }
            if (\strlen($event['line']) > $maxBytes) {
                ++$tooLong;
                continue;
            }
            // Gleiche Zeile in einer Lieferung zählt einmal; über Lieferungen hinweg erkennt die Verarbeitung Doppel.
            $lines[hash('sha256', $event['line'])] = $event['line'];
        }

        $skipped = $malformed + $tooLong;
        if ($skipped > 0) {
            $this->logger->warning(\sprintf(
                'Statistik: %d von %d Zeilen von Knoten „%s“ übersprungen, die übrigen zählen. Länger als %d Byte: %d (VECTOR_MAX_FIELD_LENGTH bei Vector senken oder stats.ingest_max_line_bytes erhöhen). Ohne die Form {"node": "…", "line": "…"}: %d (Schritt „shape“ in der Konfiguration von Vector prüfen).',
                $skipped, \count($events), $node->name, $maxBytes, $tooLong, $malformed,
            ));
        }

        if ($events !== []) {
            $this->batches->received($node->name, $this->clock->now());
        }
        if ($lines !== []) {
            $id = Uuid::v7();
            $payload = [];
            foreach ($lines as $hash => $line) {
                $payload[] = ['hash' => $hash, 'line' => $line];
            }
            $this->db->insert('ingest_batches', [
                'id' => $id->toRfc4122(),
                'node' => $node->name,
                'received_at' => $this->clock->now()->format('Y-m-d H:i:sP'),
                'lines' => json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
                'line_count' => \count($payload),
            ]);
            $this->bus->dispatch(new ProcessIngestBatchMessage($id->toRfc4122()));
        }

        return new JsonResponse(['accepted' => \count($events) - $skipped, 'skipped' => $skipped], 202);
    }

    private function tooLarge(int $maxLines): ApiException
    {
        return new ApiException(413, 'too_many_lines', \sprintf('Zu viele Zeilen in einer Anfrage. Setze batch.max_events in Vector auf höchstens %d.', $maxLines));
    }
}
