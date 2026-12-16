<?php

declare(strict_types=1);

namespace App\Sound\Infrastructure;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Sound\Application\SoundAgent;
use App\Sound\Application\SoundAgentException;
use App\Sound\Application\SoundParameters;
use App\Sound\Application\SoundPayload;
use App\Stations\Domain\Station;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * encoder-agent über HTTP mit dem Token aus INTERNAL_TOKEN_ENCODER.
 */
final readonly class HttpSoundAgent implements SoundAgent
{
    public function __construct(
        private HttpClientInterface $http,
        private PlatformConfig $platform,
        private SettingsRegistry $settings,
        private string $token,
        private LoggerInterface $logger,
    ) {
    }

    public function apply(Station $station, array $payload): void
    {
        $this->call('PUT', $station, '/sound', json_encode($payload, SoundPayload::JSON_FLAGS | \JSON_THROW_ON_ERROR));
    }

    public function meters(Station $station): array
    {
        return $this->call('GET', $station, '/sound/meters');
    }

    public function preview(Station $station, string $action): array
    {
        return $this->call('POST', $station, '/sound/preview', json_encode(['action' => $action], \JSON_THROW_ON_ERROR));
    }

    public function previewStream(Station $station, int $maxSeconds): iterable
    {
        $url = $this->platform->previewUrl($station->harborPort(), SoundParameters::PREVIEW_MOUNT);
        $timeout = $this->timeoutSeconds();
        try {
            $response = $this->http->request('GET', $url, [
                // output.harbor prüft nur das Kennwort; der Name ist beliebig.
                'auth_basic' => ['control', $this->token],
                'timeout' => $timeout,
                'max_duration' => (float) $maxSeconds,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new SoundAgentException(409, 'preview_not_running', 'Das Vorhören läuft gerade nicht. Starte es erneut.');
            }
            foreach ($this->http->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    continue;
                }
                yield $chunk->getContent();
            }
        } catch (TimeoutException) {
            // Höchstdauer erreicht: Die Oberfläche startet das Vorhören bei Bedarf neu.
            return;
        } catch (TransportExceptionInterface $e) {
            throw $this->unreachable($station, $e);
        }
    }

    /** @return array<string, mixed> */
    private function call(string $method, Station $station, string $path, ?string $body = null): array
    {
        $url = rtrim($this->platform->encoderAgentUrl, '/').'/stations/'.rawurlencode($station->slug()).$path;
        try {
            $response = $this->http->request($method, $url, array_filter([
                'headers' => ['Authorization' => 'Bearer '.$this->token, 'Content-Type' => 'application/json'],
                'body' => $body,
                'timeout' => $this->timeoutSeconds(),
                'max_duration' => $this->timeoutSeconds() * 2,
            ], static fn (mixed $v): bool => $v !== null));
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw $this->unreachable($station, $e);
        }
        if ($status === 204) {
            return [];
        }
        $data = json_decode($content, true);
        if ($status >= 400) {
            throw $this->agentError($status, \is_array($data) ? $data : [], $station);
        }
        if (!\is_array($data)) {
            throw new SoundAgentException(502, 'encoder_invalid_reply', 'Der Encoder hat mit unlesbaren Daten geantwortet. Versuche es gleich noch einmal; bleibt es so, prüfe das Protokoll des Encoders.');
        }

        return $data;
    }

    /** @param array<array-key, mixed> $data */
    private function agentError(int $status, array $data, Station $station): SoundAgentException
    {
        $error = \is_array($data['error'] ?? null) ? $data['error'] : [];
        $code = \is_string($error['code'] ?? null) ? $error['code'] : 'encoder_error';
        $message = \is_string($error['message'] ?? null) ? $error['message'] : sprintf('Der Encoder hat die Anfrage mit Status %d abgelehnt. Prüfe das Protokoll des Encoders.', $status);

        return match (true) {
            // Der Agent kennt den Sender noch nicht: Er holt ihn mit dem nächsten Abgleich.
            $status === 404 => new SoundAgentException(409, 'encoder_not_ready', sprintf('Der Encoder kennt den Sender „%s“ noch nicht. Er übernimmt ihn mit dem nächsten Abgleich; versuche es gleich noch einmal.', $station->name())),
            $status === 401 => new SoundAgentException(502, 'encoder_token', 'Der Encoder hat das Token von control abgelehnt. Prüfe, ob INTERNAL_TOKEN_ENCODER bei control und CONTROL_TOKEN beim Encoder gleich sind.'),
            $status === 409, $status === 422 => new SoundAgentException($status, $code, $message),
            default => new SoundAgentException(502, $code, $message),
        };
    }

    private function timeoutSeconds(): float
    {
        return $this->settings->int('sound.agent_timeout_ms') / 1000;
    }

    private function unreachable(Station $station, TransportExceptionInterface $e): SoundAgentException
    {
        $this->logger->warning('encoder-agent für {station} nicht erreichbar: {reason}', ['station' => $station->slug(), 'reason' => $e->getMessage()]);

        return SoundAgentException::unreachable();
    }
}
