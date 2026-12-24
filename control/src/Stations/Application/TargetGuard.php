<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Delivery\Application\DnsQueryFailed;
use App\Delivery\Application\DnsResolver;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Prüft Ziele, zu denen der Encoder auf Wunsch eines Senders verbindet (Abholadresse, Weiterleitung). Ohne Prüfung
 * reicht ein Eintrag wie „control“ oder eine private Adresse, um das interne Netz zu erreichen (Issue 60).
 *
 * Die Prüfung beim Speichern und beim Bauen des Skripts deckt DNS-Wechsel kurz vor dem Verbinden und
 * HTTP-Weiterleitungen nicht ab; dafür braucht es die Netztrennung (Issue 67).
 */
final readonly class TargetGuard
{
    private const REFUSAL = 'zeigt in ein internes Netz. Die Plattform verbindet nur zu öffentlich erreichbaren Servern. Trag die öffentliche Adresse ein oder frag den Betrieb, ob er das Ziel freigibt.';

    public function __construct(private SettingsRegistry $settings, private DnsResolver $dns)
    {
    }

    /** Meldung, warum der Host als Ziel nicht erlaubt ist, sonst null. */
    public function problem(string $host): ?string
    {
        return $this->inspect($host)[0];
    }

    /**
     * Prüft den Host unmittelbar vor einer Verbindung, die control selbst aufbaut. Wer genau die zurückgegebene Adresse
     * anwählt, landet auch dann im geprüften Ziel, wenn sich DNS dazwischen ändert.
     *
     * @return array{0: ?string, 1: ?string} Meldung, warum das Ziel ausscheidet, sonst null; dazu die Adresse. Ohne
     *                                       Adresse ist das Ziel eine IP-Adresse oder vom Betrieb freigegeben.
     */
    public function connection(string $host): array
    {
        [$problem, $addresses] = $this->inspect($host);
        if ($problem !== null) {
            return [$problem, null];
        }
        if ($addresses === null) {
            return [null, null];
        }
        if ($addresses === []) {
            return [\sprintf('Der Server „%s“ ist im DNS nicht zu finden.', $host), null];
        }
        $ipv4 = array_filter($addresses, static fn (string $a): bool => filter_var($a, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false);

        return [null, array_values($ipv4)[0] ?? $addresses[0]];
    }

    /** @return array{0: ?string, 1: list<string>|null} Meldung oder null; Adressen aus dem DNS, null ohne DNS-Abfrage */
    private function inspect(string $host): array
    {
        $host = mb_strtolower(rtrim(trim($host, " []\t"), '.'));
        $allowed = $this->settings->list('security.allowed_targets');
        if (\in_array($host, $allowed, true)) {
            return [null, null];
        }
        $refused = \sprintf('„%s“ %s', $host, self::REFUSAL);

        if (filter_var($host, \FILTER_VALIDATE_IP) !== false) {
            return [$this->blocked($host, $allowed) ? $refused : null, null];
        }
        $labels = explode('.', $host);
        // Ein Name ohne Punkt ist ein Dienst im eigenen Netz; endet er auf eine Zahl, ist es eine Adresse in anderer Schreibweise.
        if (\count($labels) < 2 || preg_match('~^(\d+|0x[0-9a-f]+)$~', $labels[\count($labels) - 1]) === 1) {
            return [$refused, null];
        }
        try {
            $addresses = $this->dns->addresses($host);
        } catch (DnsQueryFailed) {
            // Antwortet DNS nicht, bleibt das Ziel erlaubt, wie ein Name ohne Eintrag: Ein laufender Sender darf daran nicht hängen.
            $addresses = [];
        }
        foreach ($addresses as $address) {
            if ($this->blocked($address, $allowed)) {
                return [$refused, null];
            }
        }

        return [null, $addresses];
    }

    /** Wie problem(), für eine vollständige http(s)-Adresse. */
    public function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if (str_contains($url, '\\') || !\is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return 'Die Adresse braucht die Form http://server.example/pfad, ohne Benutzername, Passwort und „\\“.';
        }

        return $this->problem($parts['host']);
    }

    /** @param list<string> $allowed */
    private function blocked(string $address, array $allowed): bool
    {
        // IPv4 in IPv6-Schreibweise zählt wie IPv4.
        if (preg_match('~^::ffff:(\d+\.\d+\.\d+\.\d+)$~i', $address, $m) === 1) {
            $address = $m[1];
        }
        if ($allowed !== [] && IpUtils::checkIp($address, $allowed)) {
            return false;
        }
        $blocked = $this->settings->list('security.blocked_networks');

        return $blocked !== [] && IpUtils::checkIp($address, $blocked);
    }
}
