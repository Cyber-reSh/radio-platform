<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use App\Stations\Domain\Station;
use App\Video\Domain\VideoChannel;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Entscheidet, ob ein Sendeprogramm auf einen Pfad der Annahme senden darf: Der Pfad nennt den Sender, der Schlüssel
 * weist ihn aus. Die Datenbank bekommt dafür eine Frist, denn das Sendeprogramm wartet auf die Antwort.
 */
final readonly class IngestAuth
{
    /** Weg und Adressen, über die die Kodierung das ankommende Bild liest: RTSP von der Annahme selbst (Loopback). */
    private const TRANSCODER_PROTOCOL = 'rtsp';
    private const TRANSCODER_ADDRESSES = ['127.0.0.0/8', '::1'];

    public const KEY_MISSING = 'video_key_missing';
    public const KEY_INVALID = 'video_key_invalid';
    public const OFF = 'video_off';

    /** SQLSTATE von PostgreSQL: Abbruch nach statement_timeout und nach lock_timeout. */
    private const TIMEOUT_STATES = ['57014', '55P03'];

    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @param array<mixed> $payload Angaben von MediaMTX: action, path, protocol, user, password, token, query */
    public function decide(array $payload): IngestDecision
    {
        $action = self::text($payload, 'action');
        if ($action === 'read' && self::text($payload, 'protocol') === self::TRANSCODER_PROTOCOL && IpUtils::checkIp(self::text($payload, 'ip'), self::TRANSCODER_ADDRESSES)) {
            // Die Kodierung liest das Bild in der Annahme selbst; RTSP hört dort nur auf der eigenen Adresse.
            return IngestDecision::accepted();
        }
        if ($action !== 'publish') {
            return IngestDecision::denied(403, 'video_action_denied', sprintf('Über die Annahme lässt sich nur senden (publish), angefragt war „%s“. Zuschauer bekommen das Bild über die Adresse des Senders.', $action));
        }
        $path = self::text($payload, 'path');
        if (preg_match('~^'.preg_quote(VideoChannel::PATH_PREFIX, '~').'/([a-z0-9][a-z0-9-]*)$~', $path, $match) !== 1) {
            return self::unknownPath($path);
        }
        parse_str(self::text($payload, 'query'), $query);
        $key = self::text($payload, 'password') ?: self::text($payload, 'token') ?: (\is_string($query['key'] ?? null) ? $query['key'] : '');

        $limit = $this->settings->int('video.auth_timeout_ms');
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $previous = (string) $connection->fetchOne('SHOW statement_timeout');
            $connection->executeStatement("SELECT set_config('statement_timeout', ?, true)", [$limit.'ms']);
            $decision = $this->check($match[1], $path, $key, self::text($payload, 'protocol'));
            $this->em->flush();
            $connection->executeStatement("SELECT set_config('statement_timeout', ?, true)", [$previous]);
            $connection->commit();

            return $decision;
        } catch (DbalException $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($e instanceof DriverException && \in_array($e->getSQLState(), self::TIMEOUT_STATES, true)) {
                return IngestDecision::denied(503, 'video_auth_slow', sprintf('Die Datenbank hat für die Prüfung des Streamschlüssels länger als %d Millisekunden gebraucht. Das Sendeprogramm versucht es erneut; hält das an, prüfe die Last der Datenbank oder erhöhe die Einstellung „Frist für die Prüfung des Streamschlüssels“.', $limit));
            }

            return IngestDecision::denied(503, 'video_auth_unavailable', 'Die Datenbank ist für die Prüfung des Streamschlüssels nicht erreichbar. Das Sendeprogramm versucht es erneut; hält das an, prüfe den Dienst „postgres“.');
        }
    }

    /** Grund einer Ablehnung in Worten, wie ihn auch die Oberfläche des Senders zeigt. */
    public static function reason(string $code, string $slug): string
    {
        return match ($code) {
            self::OFF => sprintf('Für den Sender „%s“ ist Video ausgeschaltet. Schalte es in der Oberfläche unter „Video“ ein und verbinde das Sendeprogramm neu.', $slug),
            self::KEY_MISSING => sprintf('Es fehlt der Streamschlüssel für den Sender „%s“. Trag die Adresse aus der Oberfläche unter „Video“ vollständig im Sendeprogramm ein.', $slug),
            default => sprintf('Der Streamschlüssel passt nicht zum Sender „%s“. Prüfe die Adresse im Sendeprogramm oder erzeuge unter „Video“ einen neuen Schlüssel.', $slug),
        };
    }

    private function check(string $slug, string $path, string $key, string $protocol): IngestDecision
    {
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => $slug]);
        if (!$station instanceof Station) {
            return self::unknownPath($path);
        }
        $channel = $this->em->getRepository(VideoChannel::class)->findOneBy(['station' => $station]);
        if (!$channel instanceof VideoChannel || !$channel->isEnabled() || !$station->isEnabled()) {
            return $this->reject($channel, 403, self::OFF, $slug);
        }
        if ($key === '') {
            return $this->reject($channel, 401, self::KEY_MISSING, $slug);
        }
        $hash = hash('sha256', $key);
        if (!hash_equals((string) $channel->keyHash(), $hash)) {
            // Der Schlüssel eines anderen Senders auf diesem Pfad: ein Versehen oder ein Versuch, dessen Programm zu kapern.
            $owner = $this->em->getRepository(VideoChannel::class)->findOneBy(['keyHash' => $hash]);
            if ($owner instanceof VideoChannel) {
                $this->audit->record(null, 'video.foreign_key_rejected', 'station', $slug, ['key_of' => $owner->station()->slug(), 'protocol' => $protocol]);
            }

            return $this->reject($channel, 401, self::KEY_INVALID, $slug);
        }
        $channel->accepted();

        return IngestDecision::accepted();
    }

    private function reject(?VideoChannel $channel, int $status, string $code, string $slug): IngestDecision
    {
        $channel?->rejected($this->clock->now(), $code);

        return IngestDecision::denied($status, $code, self::reason($code, $slug));
    }

    private static function unknownPath(string $path): IngestDecision
    {
        return IngestDecision::denied(403, 'video_path_unknown', sprintf('Der Pfad „%s“ gehört zu keinem Sender. Gesendet wird auf %s; die genaue Adresse steht in der Oberfläche unter „Video“.', mb_substr($path, 0, 120), VideoChannel::pathFor('<Kürzel des Senders>')));
    }

    /** @param array<mixed> $payload */
    private static function text(array $payload, string $field): string
    {
        return \is_string($payload[$field] ?? null) ? $payload[$field] : '';
    }
}
