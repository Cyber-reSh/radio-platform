<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;

/**
 * Beurteilt, ob Hörerdaten ankommen. Traefik schreibt eine Zeile erst am Ende einer Verbindung, langes Schweigen allein
 * sagt deshalb nichts: Wer den ganzen Tag hört, erzeugt bis dahin keine Zeile. Sinkt aber die Hörerzahl von Icecast, muss
 * eine Zeile entstanden sein. Kommt danach `alerts.ingest_silence_minutes` lang nichts an, ist der Weg unterbrochen.
 */
final readonly class IngestHealth
{
    public function __construct(
        private Connection $db,
        private SettingsRegistry $settings,
        private IngestTokens $tokens,
    ) {
    }

    public function report(\DateTimeImmutable $now): IngestReport
    {
        $received = $this->db->fetchAllKeyValue('SELECT name, last_received_at FROM ingest_nodes');
        $limit = $this->settings->int('alerts.ingest_silence_minutes');
        $nodes = [];
        $silent = [];
        $last = null;
        foreach ($this->tokens->nodes() as $name) {
            $at = isset($received[$name]) ? new \DateTimeImmutable((string) $received[$name]) : null;
            $last = max($last, $at);
            $isSilent = $limit > 0 && $this->isSilent($at, $now, $limit);
            if ($isSilent) {
                $silent[] = $name;
            }
            $nodes[] = ['name' => $name, 'state' => $isSilent ? IngestReport::STATE_WARN : IngestReport::STATE_OK, 'last_received_at' => $at];
        }
        $batches = $this->batches($now);
        [$state, $label, $message] = $this->assess($nodes, $silent, $last, $batches);
        if ($state === IngestReport::STATE_ERROR) {
            $nodes = array_map(static fn (array $n): array => ['state' => IngestReport::STATE_ERROR] + $n, $nodes);
        }

        return new IngestReport($state, $label, $message, $nodes, $batches['failed'] + $batches['stalled'], $last);
    }

    /** Ging seit dem letzten Empfang ein Hörer, und ist das länger her als erlaubt? */
    private function isSilent(?\DateTimeImmutable $lastReceivedAt, \DateTimeImmutable $now, int $minutes): bool
    {
        $drop = $this->db->fetchOne(
            'SELECT MIN(sampled_at) FROM (SELECT sampled_at, listeners, LAG(listeners) OVER (PARTITION BY station_id ORDER BY sampled_at) AS previous
             FROM listener_samples WHERE sampled_at > ?) samples WHERE listeners < previous',
            [($lastReceivedAt ?? new \DateTimeImmutable('@0'))->format('Y-m-d H:i:sP')],
        );

        return \is_string($drop) && $now->getTimestamp() - (new \DateTimeImmutable($drop))->getTimestamp() >= $minutes * 60;
    }

    /** @return array{failed: int, failed_lines: int, failed_since: ?string, stalled: int} */
    private function batches(\DateTimeImmutable $now): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE failed_at IS NOT NULL) AS failed, COALESCE(SUM(line_count) FILTER (WHERE failed_at IS NOT NULL), 0) AS failed_lines,
                    MIN(failed_at) AS failed_since, COUNT(*) FILTER (WHERE failed_at IS NULL AND received_at < ?) AS stalled FROM ingest_batches',
            [$now->modify(\sprintf('-%d minutes', $this->settings->int('stats.ingest_waiting_minutes')))->format('Y-m-d H:i:sP')],
        ) ?: [];

        return [
            'failed' => (int) ($row['failed'] ?? 0),
            'failed_lines' => (int) ($row['failed_lines'] ?? 0),
            'failed_since' => isset($row['failed_since']) ? (string) $row['failed_since'] : null,
            'stalled' => (int) ($row['stalled'] ?? 0),
        ];
    }

    /**
     * @param list<array{name: string, state: string, last_received_at: ?\DateTimeImmutable}>            $nodes
     * @param list<string>                                                                                $silent
     * @param array{failed: int, failed_lines: int, failed_since: ?string, stalled: int} $batches
     *
     * @return array{string, string, string} Zustand, kurzes Wort dafür, Erklärung
     */
    private function assess(array $nodes, array $silent, ?\DateTimeImmutable $last, array $batches): array
    {
        if ($nodes === []) {
            return [IngestReport::STATE_ERROR, 'nicht eingerichtet', ($this->tokens->error() ?? 'INGEST_TOKENS ist leer.').' Ohne Knoten nimmt die Plattform keine Hörerdaten an, die Statistik bleibt leer.'];
        }
        if (\count($silent) === \count($nodes)) {
            return [IngestReport::STATE_ERROR, 'keine Daten', ($last === null
                ? 'Es sind noch nie Hörerdaten angekommen, obwohl Hörer da waren.'
                : \sprintf('Seit dem %s kommen keine Hörerdaten mehr an, obwohl danach Hörer gegangen sind.', $this->format($last)))
                .' In der Statistik sieht das aus, als hörte niemand zu. Prüfe auf dem Server mit „docker compose logs vector“, ob der Dienst „vector“ läuft und sein Token (INGEST_TOKEN) zu INGEST_TOKENS von control passt. Vector liefert aufgestaute Zeilen nach.'];
        }
        $hints = [];
        if ($silent !== []) {
            $hints['Knoten liefert nicht'] = \sprintf('%s „%s“ kommt nichts an, obwohl Hörer gegangen sind. Prüfe dort den Dienst „vector“.', \count($silent) === 1 ? 'Vom Knoten' : 'Von den Knoten', implode('“, „', $silent));
        }
        if ($batches['failed'] > 0) {
            $deletion = (new \DateTimeImmutable((string) $batches['failed_since']))->modify(\sprintf('+%d days', $this->settings->int('stats.failed_batch_days')));
            $hints['Lieferung gescheitert'] = \sprintf(
                '%s in der Statistik, die Verarbeitung ist gescheitert. Der Grund steht im Log des Dienstes „worker“. Behebe ihn und starte dann einen neuen Versuch; ab dem %s löscht die Plattform die Rohdaten.',
                ($batches['failed'] === 1 ? '1 Lieferung' : $batches['failed'].' Lieferungen').' mit '.($batches['failed_lines'] === 1 ? '1 Zeile' : $batches['failed_lines'].' Zeilen').($batches['failed'] === 1 ? ' fehlt' : ' fehlen'), $this->format($deletion),
            );
        }
        if ($batches['stalled'] > 0) {
            $hints['Verarbeitung hängt'] = \sprintf('%s seit über %d Minuten auf die Verarbeitung. Prüfe auf dem Server mit „deploy.sh status“, ob der Dienst „worker“ läuft.',
                $batches['stalled'] === 1 ? '1 Lieferung wartet' : $batches['stalled'].' Lieferungen warten', $this->settings->int('stats.ingest_waiting_minutes'));
        }
        if ($hints !== []) {
            return [IngestReport::STATE_WARN, array_key_first($hints), implode(' ', $hints)];
        }

        return $last === null
            ? [IngestReport::STATE_WARN, 'noch keine Daten', 'Die ersten Hörerdaten kommen an, sobald ein Hörer seine Verbindung beendet.']
            : [IngestReport::STATE_OK, 'kommen an', \sprintf('Zuletzt am %s.', $this->format($last))];
    }

    private function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y \u\m H:i \U\h\r');
    }
}
