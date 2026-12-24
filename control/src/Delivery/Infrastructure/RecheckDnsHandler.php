<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Alerts\Application\SourceDownCheck;
use App\Delivery\Application\DnsCheck;
use App\Delivery\Domain\CustomHost;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecheckDnsHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private DnsCheck $dns,
        private SourceDownCheck $alarm,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int Zahl der geprüften Domains */
    public function __invoke(RecheckDnsMessage $message): int
    {
        $now = $this->clock->now();
        $due = $now->modify(\sprintf('-%d seconds', $this->settings->int('delivery.dns_recheck_interval_seconds')));
        /** @var list<CustomHost> $hosts */
        $hosts = $this->em->createQueryBuilder()->select('h')->from(CustomHost::class, 'h')
            ->where('h.dnsCheckedAt IS NULL OR h.dnsCheckedAt <= :due')
            ->setParameter('due', $due, 'datetimetz_immutable')
            ->getQuery()->getResult();

        $limit = $this->dns->missesBeforeOffline();
        /** @var array<string, array{station: Station, offline: bool, hosts: list<array{name: string, reason: string}>}> $announce */
        $announce = [];
        foreach ($hosts as $host) {
            $before = $host->dnsOk();
            $beforeReady = $host->isReady();
            $beforeMisses = $host->dnsMisses();
            $missing = $this->dns->refresh($host, $now, scheduled: true);
            // Die Mail kommt eine Prüfung vor dem Abschalten; ohne Vorlauf (Grenze 1) mit dem Abschalten.
            if ($host->dnsMisses() > $beforeMisses && $host->dnsMisses() === max(1, $limit - 1)) {
                $key = $host->station()->id()->toRfc4122();
                $announce[$key] ??= ['station' => $host->station(), 'offline' => $limit === 1, 'hosts' => []];
                $announce[$key]['hosts'][] = ['name' => $host->host(), 'reason' => $missing->message ?? ''];
            }
            if ($host->dnsMisses() > $beforeMisses) {
                $this->logger->warning('DNS-Eintrag für {host} fehlt, Prüfung {misses} von {limit}: {message} {tls}', ['host' => $host->host(), 'misses' => $host->dnsMisses(), 'limit' => $limit, 'message' => (string) $host->dnsMessage(), 'tls' => (string) $host->tlsMessage()]);
            } elseif ($before !== $host->dnsOk() || $beforeReady !== $host->isReady()) {
                $this->logger->notice('DNS-Prüfung für {host}: {message} {tls}', ['host' => $host->host(), 'message' => (string) $host->dnsMessage(), 'tls' => (string) $host->tlsMessage()]);
            }
        }
        $this->em->flush();
        foreach ($announce as $group) {
            $this->alarm->hostsMissing($group['station'], $group['hosts'], $group['offline']);
        }

        return \count($hosts);
    }
}
