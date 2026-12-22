<?php

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * Einstellungen für das Ausrollen aus den Umgebungsvariablen, geprüft und mit verständlichen Meldungen.
 */
final readonly class PlatformConfig
{
    public int $portRangeStart;
    public int $portRangeEnd;
    /** @var list<int> */
    public array $legacyListenerPorts;
    /** @var list<string> */
    public array $platformPublicIps;
    public string $fallbackDir;
    public int $encoderPreviewPortOffset;
    /** Domain der Zuspielung mit TLS: `<kürzel>.<ingestDomain>`, Port 443. */
    public string $ingestDomain;
    /** Domain der Zuspielung ohne TLS für ältere Sendeprogramme; leer, wenn INGEST_LEGACY_PORT leer ist. */
    public string $ingestLegacyDomain;
    /** Port der Zuspielung ohne TLS; null, wenn INGEST_LEGACY_PORT 0 ist (abgeschaltet). */
    public ?int $ingestLegacyPort;
    /** Zone der Plattform für Zertifikate eigener Domains über DNS-Alias; null = dieser Weg ist aus. */
    public ?string $acmeAliasDomain;

    /** Domain der Hörer-Adressen je Sender: `<kürzel>.<outDomain>`. */
    public string $outDomain;
    /** Ports der Sendeprogramme direkt am Server offen (nötig für Shoutcast-v1-Sendeprogramme). */
    public bool $encoderPortsPublic;

    private const DOMAIN_PATTERN = '~^(?=.{1,240}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$~';

    public function __construct(
        public string $platformDomain,
        public string $platformHost,
        public string $appHost,
        public string $ingestHost,
        public string $originPublicUrl,
        public string $icecastInternalUrl,
        public string $encoderAgentUrl,
        string $encoderPortRange,
        string $legacyListenerPorts,
        string $platformPublicIps,
        string $fallbackDir,
        string $projectDir,
        string $encoderPreviewPortOffset = '10000',
        string $ingestDomain = '',
        string $ingestLegacyDomain = '',
        string $outDomain = '',
        string $ingestLegacyPort = '8000',
        string $encoderPortsPublic = '0',
        string $acmeAliasDomain = '',
    ) {
        if (!preg_match('/^\s*(\d{2,5})\s*-\s*(\d{2,5})\s*$/', $encoderPortRange, $m) || (int) $m[1] > (int) $m[2] || (int) $m[2] > 65534) {
            throw new \InvalidArgumentException(sprintf('ENCODER_PORT_RANGE „%s“ ist ungültig. Erwartet wird ein Bereich wie 8100-8299 mit Ports bis 65534.', $encoderPortRange));
        }
        $this->portRangeStart = (int) $m[1];
        $this->portRangeEnd = (int) $m[2];

        $ports = [];
        foreach (array_filter(array_map('trim', explode(',', $legacyListenerPorts))) as $port) {
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                throw new \InvalidArgumentException(sprintf('LEGACY_LISTENER_PORTS enthält „%s“. Erlaubt sind Ports von 1 bis 65535, getrennt durch Komma.', $port));
            }
            $ports[] = (int) $port;
        }
        $this->legacyListenerPorts = $ports;

        $ips = [];
        foreach (array_filter(array_map('trim', explode(',', $platformPublicIps))) as $ip) {
            if (filter_var($ip, \FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException(sprintf('PLATFORM_PUBLIC_IPS enthält „%s“. Erlaubt sind IPv4- und IPv6-Adressen, getrennt durch Komma.', $ip));
            }
            $ips[] = $ip;
        }
        $this->platformPublicIps = $ips;

        $offset = trim($encoderPreviewPortOffset);
        if (!ctype_digit($offset) || (int) $offset < 1 || $this->portRangeEnd + (int) $offset > 65535) {
            throw new \InvalidArgumentException(sprintf('ENCODER_PREVIEW_PORT_OFFSET „%s“ ist ungültig. Erwartet wird eine Zahl ab 1, mit der der höchste Port aus ENCODER_PORT_RANGE (%d) höchstens 65535 ergibt.', $encoderPreviewPortOffset, $this->portRangeEnd));
        }
        $this->encoderPreviewPortOffset = (int) $offset;

        $this->ingestDomain = self::domain('INGEST_DOMAIN', $ingestDomain, 'in.'.$platformDomain);
        $this->ingestLegacyDomain = self::domain('INGEST_LEGACY_DOMAIN', $ingestLegacyDomain, 'in-legacy.'.$platformDomain);
        $this->outDomain = self::domain('OUT_DOMAIN', $outDomain, 'out.'.$platformDomain);
        $domains = [$this->ingestDomain, $this->ingestLegacyDomain, $this->outDomain];
        if (\count(array_unique($domains)) !== 3) {
            throw new \InvalidArgumentException(sprintf('INGEST_DOMAIN, INGEST_LEGACY_DOMAIN und OUT_DOMAIN müssen verschieden sein, sind aber %s. Nimm etwa in.<domain>, in-legacy.<domain> und out.<domain>.', implode(', ', $domains)));
        }

        $legacyPort = trim($ingestLegacyPort);
        if ($legacyPort === '' || $legacyPort === '0') {
            $this->ingestLegacyPort = null;
        } elseif (!ctype_digit($legacyPort) || (int) $legacyPort < 1 || (int) $legacyPort > 65535 || \in_array((int) $legacyPort, [80, 443], true)
            || ((int) $legacyPort >= $this->portRangeStart && (int) $legacyPort <= $this->portRangeEnd + 1) || \in_array((int) $legacyPort, $this->legacyListenerPorts, true)) {
            throw new \InvalidArgumentException(sprintf('INGEST_LEGACY_PORT „%s“ ist ungültig. Erlaubt ist ein Port von 1 bis 65535 außer 80, 443, dem Bereich aus ENCODER_PORT_RANGE und LEGACY_LISTENER_PORTS, etwa 8000. 0 schaltet die Zuspielung ohne TLS ab.', $ingestLegacyPort));
        } else {
            $this->ingestLegacyPort = (int) $legacyPort;
        }

        $public = strtolower(trim($encoderPortsPublic));
        if (!\in_array($public, ['', '0', '1', 'true', 'false'], true)) {
            throw new \InvalidArgumentException(sprintf('ENCODER_PORTS_PUBLIC „%s“ ist ungültig. Erlaubt sind 1 (Ports der Sendeprogramme offen) und 0 (nur über die Adresse der Zuspielung).', $encoderPortsPublic));
        }
        $this->encoderPortsPublic = \in_array($public, ['1', 'true'], true);

        $alias = strtolower(rtrim(trim($acmeAliasDomain), '.'));
        if ($alias !== '' && preg_match(self::DOMAIN_PATTERN, $alias) !== 1) {
            throw new \InvalidArgumentException(sprintf('ACME_ALIAS_DOMAIN „%s“ ist kein gültiger Domainname. Erwartet wird etwa acme.%s; leer lassen schaltet Zertifikate über DNS-Alias für eigene Domains ab.', $acmeAliasDomain, $platformDomain));
        }
        $this->acmeAliasDomain = $alias === '' ? null : $alias;

        $this->fallbackDir = str_starts_with($fallbackDir, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $fallbackDir) ? $fallbackDir : $projectDir.'/'.$fallbackDir;
    }

    private static function domain(string $name, string $value, string $default): string
    {
        $domain = strtolower(rtrim(trim($value) === '' ? $default : trim($value), '.'));
        if (preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s „%s“ ist kein gültiger Domainname. Erwartet wird etwa %s; leer lassen nimmt diese Vorgabe.', $name, $value === '' ? $domain : $value, $default));
        }

        return $domain;
    }

    /** Adresse der Zuspielung mit TLS. */
    /**
     * Alle eigenen Namen der Plattform. Sie und ihre Unterdomains lassen sich nicht als eigene Domain eines Senders
     * eintragen, auch wenn sie außerhalb von PLATFORM_DOMAIN liegen.
     *
     * @return list<string>
     */
    public function ownNames(): array
    {
        $names = [$this->platformDomain, $this->platformHost, $this->appHost, $this->ingestHost, $this->ingestDomain, $this->ingestLegacyDomain, $this->outDomain,
            (string) parse_url($this->originPublicUrl, \PHP_URL_HOST), (string) $this->acmeAliasDomain];

        return array_values(array_unique(array_filter(array_map(static fn (string $name): string => mb_strtolower(rtrim($name, '.')), $names), static fn (string $name): bool => $name !== '')));
    }

    public function ingestHostFor(string $station): string
    {
        return $station.'.'.$this->ingestDomain;
    }

    /** Adresse der Zuspielung ohne TLS, null wenn abgeschaltet. */
    public function ingestLegacyHostFor(string $station): ?string
    {
        return $this->ingestLegacyPort === null ? null : $station.'.'.$this->ingestLegacyDomain;
    }

    /** Hörer-Adresse des Senders. */
    public function outHostFor(string $station): string
    {
        return $station.'.'.$this->outDomain;
    }

    /** Stream unter der Hörer-Adresse des Senders, etwa https://wismar.out.example.org/mp3. */
    /** Ziel des CNAME von `_acme-challenge.<host>` beim Weg „DNS-Alias“: Punkte des Hosts werden Bindestriche. */
    public function acmeAliasTargetFor(string $host): ?string
    {
        if ($this->acmeAliasDomain === null) {
            return null;
        }

        return str_replace('.', '-', mb_strtolower(rtrim($host, '.'))).'.'.$this->acmeAliasDomain;
    }

    /** Kürzel des Senders zur Hörer-Adresse `<kürzel>.<outDomain>`, sonst null. */
    public function stationSlugFromOutHost(string $host): ?string
    {
        $host = mb_strtolower(rtrim(explode(':', $host, 2)[0], '.'));
        $suffix = '.'.$this->outDomain;
        if (!str_ends_with($host, $suffix)) {
            return null;
        }
        $label = mb_substr($host, 0, -mb_strlen($suffix));

        return preg_match('~^[a-z0-9-]+$~', $label) === 1 ? $label : null;
    }

    public function outStreamUrl(string $station, string $path, string $scheme = 'https'): string
    {
        return sprintf('%s://%s/%s', $scheme, $this->outHostFor($station), ltrim($path, '/'));
    }

    /** Port des Vorhör-Streams eines Senders im Encoder. Er wird nicht veröffentlicht. */
    public function previewPort(int $harborPort): int
    {
        return $harborPort + $this->encoderPreviewPortOffset;
    }

    /** Adresse des Vorhör-Streams im internen Netz; der Encoder läuft auf demselben Host wie der encoder-agent. */
    public function previewUrl(int $harborPort, string $mount): string
    {
        $host = parse_url($this->encoderAgentUrl, \PHP_URL_HOST);

        return sprintf('http://%s:%d/%s', \is_string($host) && $host !== '' ? $host : '127.0.0.1', $this->previewPort($harborPort), ltrim($mount, '/'));
    }

    public function streamUrl(string $station, string $stream, ?string $channel = null): string
    {
        return sprintf('https://%s/%s/%s%s', $this->platformHost, $station, $stream, $channel !== null ? '?src='.rawurlencode($channel) : '');
    }
}
