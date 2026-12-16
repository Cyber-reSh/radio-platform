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

        $this->fallbackDir = str_starts_with($fallbackDir, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $fallbackDir) ? $fallbackDir : $projectDir.'/'.$fallbackDir;
    }

    public function streamUrl(string $station, string $stream, ?string $channel = null): string
    {
        return sprintf('https://%s/%s/%s%s', $this->platformHost, $station, $stream, $channel !== null ? '?src='.rawurlencode($channel) : '');
    }
}
