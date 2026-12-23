<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\ListenerKeys;
use App\Stats\Application\ReportFigures;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;

final class ListenerKeysTest extends ApiTestCase
{
    private function key(string $ip, string $at = '2026-12-10 12:00:00'): string
    {
        return $this->service(ListenerKeys::class)->keyFor($ip, 'VLC', new \DateTimeImmutable($at));
    }

    public function testTheReportNamesTheRuleOfItsMonth(): void
    {
        $this->key('2001:db8::1', '2026-11-20 12:00:00');
        $this->service(SettingsRegistry::class)->set('stats.ipv6_prefix_bits', 56, null);
        $this->key('2001:db8::1');
        $figures = $this->service(ReportFigures::class);
        self::assertSame(64, $figures->rules('2026-11')['ipv6_prefix_bits']);
        self::assertSame(56, $figures->rules('2026-12')['ipv6_prefix_bits']);
        self::assertNull($figures->rules('2026-01')['ipv6_prefix_bits'], 'Ohne Abrufe in diesem Monat gibt es keine Regel');
    }

    /** Geräte mit IPv6 wechseln den hinteren Teil ihrer Adresse meist täglich; das Netz des Anschlusses bleibt. */
    public function testIpv6CountsTheNetworkOfTheConnection(): void
    {
        self::assertSame($this->key('2001:db8:1:2:aaaa::1'), $this->key('2001:db8:1:2:bbbb:cccc:0:99'));
        self::assertNotSame($this->key('2001:db8:1:2::1'), $this->key('2001:db8:1:3::1'));
    }

    public function testIpv4StaysExactAlsoInIpv6Notation(): void
    {
        self::assertNotSame($this->key('203.0.113.5'), $this->key('203.0.113.6'));
        self::assertSame($this->key('203.0.113.5'), $this->key('::ffff:203.0.113.5'));
        self::assertNotSame($this->key('::ffff:203.0.113.5'), $this->key('::ffff:203.0.113.6'));
    }

    public function testTheSettingAppliesFromTheNextMonth(): void
    {
        $december = $this->key('2001:db8:1:2::1');
        $this->service(SettingsRegistry::class)->set('stats.ipv6_prefix_bits', 48, null);
        $this->service(ListenerKeys::class)->reset();
        self::assertSame($december, $this->key('2001:db8:1:2::77'), 'Der laufende Monat zählt nach der Regel, mit der er begann');
        self::assertNotSame($december, $this->key('2001:db8:1:3::1'));
        self::assertSame($this->key('2001:db8:1:2::1', '2027-01-05 12:00:00'), $this->key('2001:db8:1:3::1', '2027-01-05 12:00:00'));
        self::assertNotSame($this->key('2001:db8:1:2::1', '2027-01-05 12:00:00'), $this->key('2001:db8:2:2::1', '2027-01-05 12:00:00'));
    }

    public function testMonthsFromBeforeTheRuleKeepTheFullAddress(): void
    {
        $this->key('2001:db8::1');
        $this->service(Connection::class)->executeStatement('UPDATE stats_listener_keys SET ipv6_prefix_bits = NULL');
        $this->service(ListenerKeys::class)->reset();
        self::assertNotSame($this->key('2001:db8:1:2::1'), $this->key('2001:db8:1:2::2'));
    }
}
