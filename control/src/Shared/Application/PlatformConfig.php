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

        $this->fallbackDir = str_starts_with($fallbackDir, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $fallbackDir) ? $fallbackDir : $projectDir.'/'.$fallbackDir;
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
