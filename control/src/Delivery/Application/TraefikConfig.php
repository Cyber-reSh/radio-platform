<?php

declare(strict_types=1);

namespace App\Delivery\Application;

use App\Delivery\Domain\CustomHost;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Router für Traefik (HTTP-Provider): je eigener Domain ein Router für HTTP und einer für HTTPS mit Zertifikat über
 * HTTP-01. Nur Domains mit bestandener DNS-Prüfung kommen hinein, sonst scheitert die Zertifikatsanfrage und zählt
 * gegen die Grenzen von Let's Encrypt.
 */
final readonly class TraefikConfig
{
    private const NAME_PATTERN = '~^[A-Za-z0-9@._-]+$~';

    /** @var list<string> */
    private array $httpEntryPoints;
    /** @var list<string> */
    private array $httpsEntryPoints;

    public function __construct(
        private EntityManagerInterface $em,
        private string $balancerService,
        private string $certResolver,
        string $httpEntryPoints,
        string $httpsEntryPoints,
    ) {
        foreach (['TRAEFIK_BALANCER_SERVICE' => $balancerService, 'TRAEFIK_CERT_RESOLVER' => $certResolver] as $name => $value) {
            if (preg_match(self::NAME_PATTERN, $value) !== 1) {
                throw new \InvalidArgumentException(\sprintf('%s „%s“ ist ungültig. Erlaubt sind Buchstaben, Ziffern, @, Punkt, Unterstrich und Bindestrich, etwa balancer@docker.', $name, $value));
            }
        }
        $this->httpEntryPoints = self::entryPoints('TRAEFIK_HTTP_ENTRYPOINTS', $httpEntryPoints);
        $this->httpsEntryPoints = self::entryPoints('TRAEFIK_HTTPS_ENTRYPOINTS', $httpsEntryPoints);
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        /** @var list<CustomHost> $hosts */
        $hosts = $this->em->getRepository(CustomHost::class)->findBy(['dnsOk' => true], ['host' => 'ASC']);
        $routers = [];
        foreach ($hosts as $host) {
            if (!$host->station()->isEnabled()) {
                continue;
            }
            $name = 'custom-'.preg_replace('~[^a-z0-9]+~', '-', $host->host());
            $rule = \sprintf('Host(`%s`)', $host->host());
            $routers[$name.'-http'] = ['rule' => $rule, 'entryPoints' => $this->httpEntryPoints, 'service' => $this->balancerService];
            $routers[$name.'-https'] = ['rule' => $rule, 'entryPoints' => $this->httpsEntryPoints, 'service' => $this->balancerService, 'tls' => ['certResolver' => $this->certResolver]];
        }

        return ['http' => ['routers' => $routers === [] ? new \stdClass() : $routers]];
    }

    /** @return list<string> */
    private static function entryPoints(string $name, string $value): array
    {
        $list = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
        if ($list === []) {
            throw new \InvalidArgumentException(\sprintf('%s ist leer. Trag mindestens einen Einstiegspunkt von Traefik ein, etwa web oder websecure.', $name));
        }
        foreach ($list as $entry) {
            if (preg_match(self::NAME_PATTERN, $entry) !== 1) {
                throw new \InvalidArgumentException(\sprintf('%s enthält „%s“. Erlaubt sind Namen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich, getrennt durch Komma.', $name, $entry));
            }
        }

        return $list;
    }
}
