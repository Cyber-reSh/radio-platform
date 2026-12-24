<?php

declare(strict_types=1);

namespace App\Tests\Delivery;

use App\Alerts\Domain\AlertSent;
use App\Delivery\Application\TraefikConfig;
use App\Delivery\Domain\CustomHost;
use App\Delivery\Infrastructure\RecheckDnsHandler;
use App\Delivery\Infrastructure\RecheckDnsMessage;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** Eine bestätigte Domain bleibt erreichbar, wenn nur die Abfrage scheitert oder der Eintrag kurz fehlt (Issue 191). */
final class RecheckDnsTest extends ApiTestCase
{
    private const HOST = 'listen.visador.example';
    private const TARGET = 'stream.radio.localhost';

    private MockClock $clock;
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDnsResolver::reset();
        $this->clock = new MockClock('2026-12-16 10:00:00', 'Europe/Berlin');
        Clock::set($this->clock);
        $this->station = $this->createStation('visador');
        $this->station->setAlertEmails(['alarm@example.org']);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        FakeDnsResolver::reset();
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAnOutageOfTheResolverChangesNothingForListeners(): void
    {
        $this->confirmedHost(self::HOST);
        $routers = $this->routers();
        self::assertNotSame([], $routers);

        FakeDnsResolver::outage();
        for ($i = 0; $i < 10; ++$i) {
            $this->recheck();
        }

        $host = $this->host(self::HOST);
        self::assertSame($routers, $this->routers());
        self::assertTrue($host->isReady());
        self::assertSame(0, $host->dnsMisses());
        self::assertStringContainsString('kam nicht durch', (string) $host->toArray()['dns_message']);
        self::assertEmailCount(0);

        FakeDnsResolver::outage(false);
        $this->recheck();
        self::assertStringContainsString('zeigt per CNAME auf', (string) $this->host(self::HOST)->toArray()['dns_message']);
    }

    public function testAMissingRecordCountsSeveralTimesAndIsAnnouncedBefore(): void
    {
        $this->service(SettingsRegistry::class)->set('delivery.dns_misses_before_offline', 4, null);
        $this->confirmedHost(self::HOST);
        FakeDnsResolver::remove(self::HOST);

        $this->recheck();
        $this->recheck();
        self::assertTrue($this->host(self::HOST)->isReady());
        self::assertStringContainsString('noch 2 Prüfungen', (string) $this->host(self::HOST)->toArray()['dns_message']);
        self::assertEmailCount(0);

        $this->recheck();
        self::assertNotSame([], $this->routers());
        self::assertEmailCount(1);
        $text = $this->mailText();
        self::assertStringContainsString(self::HOST, $text);
        self::assertStringContainsString('in etwa 15 Minuten', $text);
        self::assertStringContainsString('CNAME auf '.self::TARGET, $text);
        self::assertSame(1, $this->em()->getRepository(AlertSent::class)->count(['kind' => AlertSent::HOST_MISSING]));

        $this->recheck();
        self::assertSame([], $this->routers());
        self::assertFalse($this->host(self::HOST)->isReady());
        self::assertEmailCount(1);

        FakeDnsResolver::cname(self::HOST, self::TARGET);
        $this->recheck();
        self::assertNotSame([], $this->routers());
        self::assertSame(0, $this->host(self::HOST)->dnsMisses());
    }

    public function testOnlyMissesInARowCount(): void
    {
        $this->service(SettingsRegistry::class)->set('delivery.dns_misses_before_offline', 2, null);
        $this->confirmedHost(self::HOST);
        for ($i = 0; $i < 3; ++$i) {
            FakeDnsResolver::remove(self::HOST);
            $this->recheck();
            FakeDnsResolver::cname(self::HOST, self::TARGET);
            $this->recheck();
        }
        self::assertTrue($this->host(self::HOST)->isReady());
    }

    public function testWithOneAllowedMissTheMailSaysTheDomainIsOffline(): void
    {
        $this->service(SettingsRegistry::class)->set('delivery.dns_misses_before_offline', 1, null);
        $this->confirmedHost(self::HOST);
        $this->confirmedHost('radio.visador.example');
        FakeDnsResolver::remove(self::HOST);
        FakeDnsResolver::remove('radio.visador.example');

        $this->recheck();

        self::assertSame([], $this->routers());
        self::assertEmailCount(1);
        self::assertStringContainsString('sind seit dieser Prüfung nicht mehr erreichbar', $this->mailText());
        self::assertStringContainsString('radio.visador.example', $this->mailText());
    }

    public function testCheckingByHandDoesNotCountAsAMiss(): void
    {
        $host = $this->confirmedHost(self::HOST);
        $this->login($this->createUser());
        FakeDnsResolver::remove(self::HOST);
        for ($i = 0; $i < 5; ++$i) {
            $body = $this->json('POST', \sprintf('/api/stations/visador/hosts/%s/check', $host->id()->toRfc4122()));
            self::assertTrue($body['ready']);
        }
        self::assertSame(0, $body['dns_misses']);
        self::assertStringContainsString('gibt es noch keinen DNS-Eintrag', $body['dns_message']);
        self::assertStringContainsString('bleibt vorerst erreichbar', $body['dns_message']);
    }

    public function testAMissingCertificateAliasGetsTheSamePatience(): void
    {
        FakeDnsResolver::cname('_acme-challenge.'.self::HOST, 'listen-visador-example.acme.radio.localhost');
        $this->confirmedHost(self::HOST, CustomHost::TLS_DNS_ALIAS);
        FakeDnsResolver::remove('_acme-challenge.'.self::HOST);
        $this->recheck();
        $this->recheck();
        self::assertNotSame([], $this->routers());
        self::assertStringContainsString('Für das Zertifikat fehlt der Eintrag', (string) $this->host(self::HOST)->toArray()['tls_message']);
        self::assertEmailCount(1);
        self::assertStringContainsString(self::HOST.': Für das Zertifikat fehlt der Eintrag _acme-challenge.'.self::HOST, $this->mailText());
        $this->recheck();
        self::assertSame([], $this->routers());
    }

    private function confirmedHost(string $name, string $method = CustomHost::TLS_HTTP): CustomHost
    {
        FakeDnsResolver::cname($name, self::TARGET);
        $host = new CustomHost($this->station, $name);
        $host->setTlsMethod($method);
        $host->recordOwnershipCheck(true, 'belegt');
        $this->em()->persist($host);
        $this->em()->flush();
        $this->recheck();
        self::assertTrue($host->isReady());

        return $host;
    }

    private function recheck(): void
    {
        $this->clock->sleep(900);
        $this->service(RecheckDnsHandler::class)(new RecheckDnsMessage());
    }

    private function host(string $name): CustomHost
    {
        $host = $this->em()->getRepository(CustomHost::class)->findOneBy(['host' => $name]);
        self::assertInstanceOf(CustomHost::class, $host);
        $this->em()->refresh($host);

        return $host;
    }

    /** @return array<string, mixed> */
    private function routers(): array
    {
        return $this->service(TraefikConfig::class)->build();
    }
}
