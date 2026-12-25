<?php

declare(strict_types=1);

namespace App\Edges\Infrastructure;

use App\Edges\Application\ConsulException;
use App\Edges\Application\ConsulKv;
use App\Settings\Application\SettingsRegistry;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Consul über seine HTTP-Schnittstelle (PUT /v1/kv/<Schlüssel>). Die Antwort „true“ heißt gespeichert.
 */
final readonly class ConsulKvWriter implements ConsulKv
{
    public function __construct(
        private HttpClientInterface $http,
        private SettingsRegistry $settings,
        private string $address,
        private string $token,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->address) !== '';
    }

    public function put(string $key, string $value): void
    {
        if (!$this->isConfigured()) {
            throw new ConsulException('CONSUL_HTTP_ADDR ist leer, Edge-Server sind auf dieser Plattform nicht eingerichtet. Trag die Adresse von Consul in die .env ein und rolle neu aus.');
        }
        $headers = ['Content-Type: application/json'];
        if ($this->token !== '') {
            $headers[] = 'X-Consul-Token: '.$this->token;
        }
        try {
            $response = $this->http->request('PUT', rtrim(trim($this->address), '/').'/v1/kv/'.rawurlencode($key), [
                'headers' => $headers,
                'body' => $value,
                'timeout' => (float) $this->settings->int('edges.consul_timeout_seconds'),
                'max_duration' => (float) $this->settings->int('edges.consul_timeout_seconds'),
            ]);
            $status = $response->getStatusCode();
            $body = trim($response->getContent(false));
        } catch (ExceptionInterface) {
            throw new ConsulException('Consul antwortet nicht. Die Gruppen gelten weiter mit dem letzten Stand; prüfe den Dienst consul auf dem Origin.');
        }
        if ($status === 401 || $status === 403) {
            throw new ConsulException(\sprintf('Consul lehnt das Schreiben ab (HTTP %d). Die Gruppen gelten weiter mit dem letzten Stand; prüfe CONSUL_HTTP_TOKEN und dessen Rechte auf den Schlüssel „%s“.', $status, $key));
        }
        if ($status !== 200) {
            throw new ConsulException(\sprintf('Consul hat das Dokument nicht angenommen (HTTP %d). Die Gruppen gelten weiter mit dem letzten Stand; prüfe das Protokoll des Dienstes consul auf dem Origin.', $status));
        }
        if ($body !== 'true') {
            throw new ConsulException('Consul hat das Dokument nicht gespeichert. Die Gruppen gelten weiter mit dem letzten Stand; prüfe, ob Consul einen Leader hat („consul operator raft list-peers“).');
        }
    }
}
