<?php

declare(strict_types=1);

namespace App\Delivery\Application;

use App\Delivery\Domain\CustomHost;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;

/**
 * Prüft, ob eine eigene Domain eines Senders bei der Plattform ankommt: per CNAME auf PLATFORM_HOST oder mit
 * Adressen, die alle in PLATFORM_PUBLIC_IPS stehen. Ist PLATFORM_PUBLIC_IPS leer, gelten die Adressen von PLATFORM_HOST.
 */
final readonly class DnsCheck
{
    /** Vorgabe der Einstellung „delivery.ownership_record_prefix“. */
    public const DEFAULT_OWNERSHIP_PREFIX = '_radio-verify';

    /** Vorgabe der Einstellung „delivery.dns_misses_before_offline“. */
    public const DEFAULT_MISSES_BEFORE_OFFLINE = 3;

    public function __construct(private DnsResolver $resolver, private PlatformConfig $platform, private ?SettingsRegistry $settings = null)
    {
    }

    /** Name des TXT-Eintrags für den Besitznachweis, etwa `_radio-verify.listen.sender.de`. */
    public function ownershipRecordName(string $host): string
    {
        return ($this->settings?->string('delivery.ownership_record_prefix') ?? self::DEFAULT_OWNERSHIP_PREFIX).'.'.mb_strtolower(rtrim($host, '.'));
    }

    /**
     * Belegt der Sender den Besitz der Domain? Dafür steht der zufällige Wert der Eintragung als TXT-Eintrag unter der
     * Domain. Ohne diesen Nachweis könnte ein Sender die Domain eines anderen belegen, sobald sie auf die Plattform zeigt.
     */
    public function checkOwnership(CustomHost $host): DnsCheckResult
    {
        $name = $this->ownershipRecordName($host->host());
        try {
            $values = $this->resolver->txt($name);
        } catch (DnsQueryFailed $e) {
            return self::queryFailed($e);
        }
        if (\in_array($host->verificationToken(), $values, true)) {
            return new DnsCheckResult(true, \sprintf('Der TXT-Eintrag %s belegt, dass die Domain zum Sender gehört.', $name), [], []);
        }
        if ($values === []) {
            return new DnsCheckResult(false, \sprintf('Als Nachweis, dass dir die Domain gehört, fehlt der TXT-Eintrag %s mit dem Wert %s. Lege ihn beim Anbieter der Domain an und prüfe dann erneut.', $name, $host->verificationToken()), [], []);
        }

        return new DnsCheckResult(false, \sprintf('Der TXT-Eintrag %s hat einen anderen Wert. Nötig ist %s. Ändere ihn beim Anbieter der Domain und prüfe dann erneut.', $name, $host->verificationToken()), [], []);
    }

    public function pointsToPlatform(string $host): bool
    {
        return $this->check($host)->ok;
    }

    public function check(string $host): DnsCheckResult
    {
        $host = mb_strtolower(rtrim($host, '.'));
        $target = $this->platform->platformHost;
        $expected = $this->platform->platformPublicIps;
        try {
            $cnames = $this->resolver->cnames($host);
            if (\in_array($target, $cnames, true)) {
                return new DnsCheckResult(true, \sprintf('%s zeigt per CNAME auf %s.', $host, $target), $cnames, []);
            }
            $addresses = $this->resolver->addresses($host);
            if ($addresses !== [] && $expected === []) {
                $expected = $this->resolver->addresses($target);
            }
        } catch (DnsQueryFailed $e) {
            return self::queryFailed($e);
        }
        if ($addresses === []) {
            return new DnsCheckResult(false, \sprintf('Für %s gibt es noch keinen DNS-Eintrag. Lege beim Anbieter der Domain einen CNAME auf %s an.', $host, $target), $cnames, $addresses);
        }

        if ($expected === []) {
            return DnsCheckResult::undetermined(\sprintf('Die Adressen der Plattform sind unbekannt, weil %s nicht aufgelöst wird und PLATFORM_PUBLIC_IPS leer ist. Frag den Betrieb der Plattform.', $target));
        }

        $expected = array_map(self::canonical(...), $expected);
        $foreign = array_values(array_filter($addresses, static fn (string $a): bool => !\in_array(self::canonical($a), $expected, true)));
        if ($foreign === []) {
            return new DnsCheckResult(true, \sprintf('%s zeigt auf die Plattform (%s).', $host, implode(', ', $addresses)), $cnames, $addresses);
        }

        return new DnsCheckResult(false, \sprintf(
            '%s zeigt auf %s. Das ist nicht die Plattform (%s). Ändere den Eintrag beim Anbieter der Domain auf einen CNAME nach %s.',
            $host,
            implode(', ', $foreign),
            implode(', ', $expected),
            $target,
        ), $cnames, $addresses);
    }

    /**
     * Beide Prüfungen einer eigenen Domain ausführen und festhalten: zeigt sie auf die Plattform, und ist der Weg zum
     * Zertifikat bereit?
     *
     * Eine Domain, über die Hörer den Sender erreichen, bleibt am Netz, solange DNS nicht antwortet oder ein Eintrag erst
     * kurz fehlt (Issue 191). Nur regelmäßige Prüfungen ($scheduled) zählen als Fehlversuch; wer selbst nachsieht, nimmt
     * damit keine Domain vom Netz.
     *
     * @return DnsCheckResult|null das Ergebnis, das den fehlenden oder falschen Eintrag beschreibt
     */
    public function refresh(CustomHost $host, \DateTimeImmutable $now, bool $scheduled = false): ?DnsCheckResult
    {
        $dns = $this->check($host->host());
        $tls = $this->checkTls($host->host(), $host->tlsMethod(), $dns->undetermined ? $host->dnsOk() === true : $dns->ok);
        $missing = $dns->missing() ? $dns : ($tls->missing() ? $tls : null);
        if ($dns->ok && $tls->ok) {
            $host->clearDnsMisses();
        } elseif ($host->isReady() && $missing !== null) {
            if ($scheduled) {
                $host->countDnsMiss();
            }
            $left = $this->missesBeforeOffline() - $host->dnsMisses();
            if ($left > 0) {
                $patience = ' '.$this->patience($left);
                $host->keepDnsState($missing === $dns ? $dns->message.$patience : $dns->message, $now);
                $host->keepTlsState($missing === $tls ? $tls->message.$patience : null);

                return $missing;
            }
        }

        $dns->undetermined ? $host->keepDnsState($dns->message, $now) : $host->recordDnsCheck($dns->ok, $dns->message, $now);
        $tls->undetermined ? $host->keepTlsState($tls->message) : $host->recordTlsCheck($tls->ok, $tls->message);
        // Ein einmal erbrachter Nachweis bleibt gültig: Der TXT-Eintrag darf danach wieder weg.
        if ($host->ownershipOk() !== true) {
            $ownership = $this->checkOwnership($host);
            $ownership->undetermined ? $host->keepOwnershipState($ownership->message) : $host->recordOwnershipCheck($ownership->ok, $ownership->message);
        }

        return $missing;
    }

    /** So viele Prüfungen in Folge muss ein Eintrag fehlen, bis die Domain vom Netz geht. */
    public function missesBeforeOffline(): int
    {
        return $this->settings?->int('delivery.dns_misses_before_offline') ?? self::DEFAULT_MISSES_BEFORE_OFFLINE;
    }

    private function patience(int $left): string
    {
        return $left === 1
            ? 'Die Domain bleibt vorerst erreichbar. Fehlt der Eintrag auch bei der nächsten regelmäßigen Prüfung, geht sie vom Netz.'
            : \sprintf('Die Domain bleibt vorerst erreichbar. Fehlt der Eintrag noch %d Prüfungen lang, geht sie vom Netz.', $left);
    }

    private static function queryFailed(DnsQueryFailed $e): DnsCheckResult
    {
        return DnsCheckResult::undetermined(\sprintf('Die DNS-Abfrage für %s kam nicht durch. Der bisherige Stand gilt weiter, die Plattform prüft von selbst neu. Bleibt die Meldung stehen, frag den Betrieb der Plattform.', $e->host));
    }

    /** Prüft den gewählten Weg zum Zertifikat. */
    public function checkTls(string $host, string $method, bool $pointsToPlatform): DnsCheckResult
    {
        $host = mb_strtolower(rtrim($host, '.'));
        if ($method === CustomHost::TLS_HTTP) {
            return $pointsToPlatform
                ? new DnsCheckResult(true, 'Das Zertifikat kommt über HTTP. Port 80 der Plattform muss dafür von außen erreichbar sein.', [], [])
                : new DnsCheckResult(false, 'Das Zertifikat kommt, sobald die Domain auf die Plattform zeigt.', [], []);
        }
        $target = $this->platform->acmeAliasTargetFor($host);
        if ($target === null) {
            return new DnsCheckResult(false, 'Zertifikate über DNS-Alias sind auf dieser Plattform aus. Wähle HTTP oder frag den Betrieb der Plattform.', [], []);
        }
        $name = '_acme-challenge.'.$host;
        try {
            $cnames = $this->resolver->cnames($name);
        } catch (DnsQueryFailed $e) {
            return self::queryFailed($e);
        }
        if (\in_array($target, $cnames, true)) {
            return new DnsCheckResult(true, \sprintf('%s zeigt per CNAME auf %s. Das Zertifikat kommt über DNS.', $name, $target), $cnames, []);
        }
        if ($cnames === []) {
            return new DnsCheckResult(false, \sprintf('Für das Zertifikat fehlt der Eintrag %s als CNAME auf %s. Lege ihn beim Anbieter der Domain an und prüfe dann erneut.', $name, $target), [], []);
        }

        return new DnsCheckResult(false, \sprintf('%s zeigt auf %s, nötig ist %s. Ändere den CNAME beim Anbieter der Domain und prüfe dann erneut.', $name, implode(', ', $cnames), $target), $cnames, []);
    }

    /** @return list<array{name: string, type: string, value: string}> Einträge, die der Sender beim Anbieter der Domain anlegt */
    public function requiredRecords(CustomHost $host): array
    {
        $records = [['name' => $host->host(), 'type' => 'CNAME', 'value' => $this->platform->platformHost]];
        if ($host->ownershipOk() !== true) {
            $records[] = ['name' => $this->ownershipRecordName($host->host()), 'type' => 'TXT', 'value' => $host->verificationToken()];
        }
        $target = $this->platform->acmeAliasTargetFor($host->host());
        if ($host->tlsMethod() === CustomHost::TLS_DNS_ALIAS && $target !== null) {
            $records[] = ['name' => '_acme-challenge.'.$host->host(), 'type' => 'CNAME', 'value' => $target];
        }

        return $records;
    }

    /** Gleiche Schreibweise für IPv6, damit 2001:db8::10 und 2001:0db8:0:0:0:0:0:10 gleich zählen. */
    private static function canonical(string $address): string
    {
        $packed = @inet_pton($address);

        return $packed !== false ? (string) inet_ntop($packed) : mb_strtolower($address);
    }
}
