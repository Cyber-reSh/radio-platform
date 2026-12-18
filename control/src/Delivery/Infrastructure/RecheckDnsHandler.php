<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Delivery\Application\DnsCheck;
use App\Delivery\Domain\CustomHost;
use App\Settings\Application\SettingsRegistry;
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

        foreach ($hosts as $host) {
            $before = $host->dnsOk();
            $beforeReady = $host->isReady();
            $this->dns->refresh($host, $now);
            if ($before !== $host->dnsOk() || $beforeReady !== $host->isReady()) {
                $this->logger->notice('DNS-Prüfung für {host}: {message} {tls}', ['host' => $host->host(), 'message' => (string) ($host->toArray()['dns_message'] ?? ''), 'tls' => (string) ($host->toArray()['tls_message'] ?? '')]);
            }
        }
        $this->em->flush();

        return \count($hosts);
    }
}
