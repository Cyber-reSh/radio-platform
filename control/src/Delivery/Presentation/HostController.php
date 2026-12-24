<?php

declare(strict_types=1);

namespace App\Delivery\Presentation;

use App\Accounts\Domain\User;
use App\Delivery\Application\DnsCheck;
use App\Delivery\Domain\CustomHost;
use App\Delivery\Domain\HostAlias;
use App\Player\Application\PlayerTargets;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Eigene Domains eines Senders und Altadressen, unter denen Hörer und Verzeichnisse ihn bisher erreichen.
 */
final readonly class HostController
{
    private const HOST_PATTERN = '~^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$~';
    private const PATH_PATTERN = '#^/[A-Za-z0-9._~%/-]*$#';

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
        private DnsCheck $dns,
        private PlayerTargets $players,
        private PlatformConfig $platform,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/hosts', name: 'api_hosts_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        $players = $this->players->namesByHost($station);

        return new JsonResponse([
            'hosts' => array_map(fn (CustomHost $h): array => $this->present($h) + ['players' => $players[$h->host()] ?? []], $this->hosts($station)),
            'aliases' => array_map(static fn (HostAlias $a) => $a->toArray(), $this->aliases($station)),
            'legacy_ports' => $this->platform->legacyListenerPorts,
            'platform_host' => $this->platform->platformHost,
            'platform_ips' => $this->platform->platformPublicIps,
            'status_formats' => HostAlias::STATUS_FORMATS,
            'tls_methods' => $this->platform->acmeAliasDomain === null ? [CustomHost::TLS_HTTP] : CustomHost::TLS_METHODS,
        ]);
    }

    #[Route('/api/stations/{slug}/hosts', name: 'api_hosts_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $host = $this->validHost((string) JsonInput::of($request)->string('host', 'Domain', true, 253));

        $taken = $this->em->getRepository(CustomHost::class)->findOneBy(['host' => $host]);
        if ($taken instanceof CustomHost) {
            throw ApiException::conflict('host_taken', $taken->station() === $station
                ? \sprintf('%s ist bei diesem Sender schon eingetragen.', $host)
                : \sprintf('%s gehört schon zu %s. Eine Domain kann nur zu einem Sender gehören.', $host, $this->stationName($taken->station(), $user)));
        }

        $custom = new CustomHost($station, $host);
        $input = JsonInput::of($request);
        if ($input->has('tls_method')) {
            $custom->setTlsMethod($this->tlsMethod($input));
        }
        $this->dns->refresh($custom, $this->clock->now());
        $this->em->persist($custom);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.host_added', 'station', $station->slug(), ['host' => $host, 'dns_ok' => $custom->dnsOk(), 'tls_method' => $custom->tlsMethod()]);
        $this->em->flush();

        return new JsonResponse($this->present($custom), 201);
    }

    #[Route('/api/stations/{slug}/hosts/{id}/check', name: 'api_hosts_check', methods: ['POST'])]
    public function check(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $custom = $this->findHost($station, $id);
        $this->dns->refresh($custom, $this->clock->now());
        $this->audit->record($user, 'station.host_checked', 'station', $station->slug(), ['host' => $custom->host(), 'dns_ok' => $custom->dnsOk(), 'tls_ok' => $custom->tlsOk()]);
        $this->em->flush();

        return new JsonResponse($this->present($custom));
    }

    #[Route('/api/stations/{slug}/hosts/{id}', name: 'api_hosts_update', methods: ['PATCH'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $custom = $this->findHost($station, $id);
        $input = JsonInput::of($request);
        if ($input->has('tls_method')) {
            $custom->setTlsMethod($this->tlsMethod($input));
        }
        $this->dns->refresh($custom, $this->clock->now());
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.host_updated', 'station', $station->slug(), ['host' => $custom->host(), 'tls_method' => $custom->tlsMethod(), 'tls_ok' => $custom->tlsOk()]);
        $this->em->flush();

        return new JsonResponse($this->present($custom));
    }

    private function tlsMethod(JsonInput $input): string
    {
        $method = (string) $input->choice('tls_method', 'Weg zum Zertifikat', CustomHost::TLS_METHODS);
        if ($method === CustomHost::TLS_DNS_ALIAS && $this->platform->acmeAliasDomain === null) {
            throw new ApiException(422, 'tls_method_off', 'Zertifikate über DNS-Alias sind auf dieser Plattform aus. Wähle HTTP oder frag den Betrieb, ob er ACME_ALIAS_DOMAIN einrichtet.', ['fields' => ['tls_method' => 'Auf dieser Plattform aus.']]);
        }

        return $method;
    }

    /** @return array<string, mixed> */
    private function present(CustomHost $host): array
    {
        return $host->toArray() + ['records' => $this->dns->requiredRecords($host)];
    }

    #[Route('/api/stations/{slug}/hosts/{id}', name: 'api_hosts_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $custom = $this->findHost($station, $id);
        $inUse = $this->em->getRepository(HostAlias::class)->count(['station' => $station, 'host' => $custom->host()]);
        if ($inUse > 0) {
            throw ApiException::conflict('host_in_use', \sprintf('Zu %s gehören noch %d bisherige Adressen. Entferne sie zuerst, dann die Domain.', $custom->host(), $inUse));
        }
        $players = $this->players->namesByHost($station)[$custom->host()] ?? [];
        if ($players !== [] && !$request->query->getBoolean('confirm_players')) {
            throw ApiException::conflict('host_used_by_players', \sprintf('Über %s laufen noch Player: %s. Websites, deren Einbettungscode diese Domain nennt, brauchen danach einen neuen Code aus dem Baukasten. Lade die Seite neu und bestätige das Entfernen.', $custom->host(), PlayerTargets::quoted($players)), ['players' => $players]);
        }
        $this->em->remove($custom);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.host_removed', 'station', $station->slug(), ['host' => $custom->host()]);
        $this->em->flush();

        return new JsonResponse(['message' => \sprintf('%s ist entfernt. Hörer über diese Domain erreichen den Sender nicht mehr.', $custom->host())]);
    }

    #[Route('/api/stations/{slug}/aliases', name: 'api_aliases_create', methods: ['POST'])]
    public function createAlias(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);

        $host = $input->string('host', 'Domain', false, 253);
        $host = $host !== null ? mb_strtolower(rtrim(trim($host), '.')) : null;
        $port = $input->int('port', 'Port', false, 1, 65535);
        if ($host === null && $port === null) {
            throw ApiException::invalid('Eine bisherige Adresse braucht eine Domain, einen Port oder beides.', ['host' => 'Domain oder Port angeben.']);
        }
        if ($host !== null && !\in_array($host, array_map(static fn (CustomHost $h) => $h->host(), $this->hosts($station)), true)) {
            throw ApiException::invalid(\sprintf('%s ist keine eigene Domain dieses Senders. Trag sie zuerst unter „Eigene Domains“ ein.', $host), ['host' => 'Unbekannte Domain.']);
        }
        if ($port !== null && !\in_array($port, $this->platform->legacyListenerPorts, true)) {
            throw ApiException::invalid(\sprintf('Port %d ist auf dem Server nicht freigegeben. Trag ihn in LEGACY_LISTENER_PORTS ein und rolle neu aus.', $port), ['port' => 'Port nicht freigegeben.']);
        }
        $path = self::normalizePath((string) $input->string('path', 'Pfad', true, 255));
        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiger Pfad. Ein Pfad beginnt mit / und enthält Buchstaben, Ziffern, Punkt, Bindestrich oder Unterstrich, etwa /visador.mp3.', $path), ['path' => 'Ungültiger Pfad.']);
        }

        $kind = (string) $input->choice('target_kind', 'Ziel', [HostAlias::KIND_STREAM, HostAlias::KIND_STATUS]);
        $stream = null;
        $format = null;
        if ($kind === HostAlias::KIND_STREAM) {
            $streamSlug = (string) $input->string('stream', 'Stream', true, 40);
            $stream = $station->stream($streamSlug);
            if ($stream === null) {
                throw ApiException::invalid(\sprintf('Den Stream „%s“ hat dieser Sender nicht. Wähle einen Stream aus der Liste.', $streamSlug), ['stream' => 'Unbekannter Stream.']);
            }
        } else {
            $format = (string) $input->choice('status_format', 'Statusformat', HostAlias::STATUS_FORMATS);
        }

        $taken = $this->em->createQueryBuilder()->select('a')->from(HostAlias::class, 'a')
            ->where($host === null ? 'a.host IS NULL' : 'a.host = :host')
            ->andWhere($port === null ? 'a.port IS NULL' : 'a.port = :port')
            ->andWhere('a.path = :path')
            ->setParameter('path', $path);
        if ($host !== null) {
            $taken->setParameter('host', $host);
        }
        if ($port !== null) {
            $taken->setParameter('port', $port);
        }
        $existing = $taken->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($existing instanceof HostAlias) {
            throw ApiException::conflict('alias_taken', $existing->station() === $station
                ? \sprintf('Die bisherige Adresse %s gibt es bei diesem Sender schon.', self::describe($host, $port, $path))
                : \sprintf('Die bisherige Adresse %s gehört schon zu %s. Jede Adresse kann nur zu einem Sender führen.', self::describe($host, $port, $path), $this->stationName($existing->station(), $user)));
        }

        $alias = new HostAlias($station, $host, $port, $path, $kind, $stream, $format);
        $this->em->persist($alias);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.alias_added', 'station', $station->slug(), ['alias' => self::describe($host, $port, $path), 'target' => $stream?->template()->slug() ?? $format]);
        $this->em->flush();

        return new JsonResponse($alias->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/aliases/{id}', name: 'api_aliases_delete', methods: ['DELETE'])]
    public function deleteAlias(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $alias = Uuid::isValid($id) ? $this->em->getRepository(HostAlias::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$alias instanceof HostAlias) {
            throw ApiException::notFound('Diese bisherige Adresse gibt es bei diesem Sender nicht. Lade die Seite neu.');
        }
        $described = self::describe($alias->host(), $alias->port(), $alias->path());
        $this->em->remove($alias);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.alias_removed', 'station', $station->slug(), ['alias' => $described]);
        $this->em->flush();

        return new JsonResponse(['message' => \sprintf('Die bisherige Adresse %s ist entfernt.', $described)]);
    }

    private function validHost(string $raw): string
    {
        $host = mb_strtolower(rtrim(trim($raw), '.'));
        if (preg_match('~^[a-z]+://~', $host) === 1 || str_contains($host, '/') || str_contains($host, ':')) {
            throw ApiException::invalid('Trag nur den Namen der Domain ein, etwa listen.sender.de, ohne http://, Port und Pfad.', ['host' => 'Nur der Name der Domain.']);
        }
        if (preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiger Domainname. Erwartet wird ein Name wie listen.sender.de.', $host), ['host' => 'Ungültiger Domainname.']);
        }
        $domain = $this->platform->platformDomain;
        if ($host === $domain || str_ends_with($host, '.'.$domain)) {
            throw ApiException::invalid(\sprintf('%s liegt unter der Domain der Plattform. Dafür ist kein Eintrag nötig: Der Sender ist schon unter https://%s/ erreichbar.', $host, $this->platform->platformHost), ['host' => 'Name der Plattform.']);
        }

        // Auch Namen der Plattform außerhalb von PLATFORM_DOMAIN (etwa OUT_DOMAIN oder INGEST_DOMAIN) sind gesperrt:
        // Sonst ließe sich die Adresse eines anderen Senders als eigene Domain eintragen.
        foreach ($this->platform->ownNames() as $name) {
            if ($host === $name || str_ends_with($host, '.'.$name)) {
                throw ApiException::invalid(\sprintf('%s gehört zu den Adressen der Plattform (%s) und lässt sich nicht als eigene Domain eintragen. Trag eine Domain ein, die dem Sender gehört.', $host, $name), ['host' => 'Adresse der Plattform.']);
            }
        }

        return $host;
    }

    /** Gleiche Regeln wie im balancer: ohne Abfrage, ohne „;…“, ohne / am Ende. */
    private static function normalizePath(string $path): string
    {
        $path = trim($path);
        $path = explode('?', $path, 2)[0];
        $path = explode(';', $path, 2)[0];
        $path = rtrim($path, '/');

        return $path === '' ? '/' : (str_starts_with($path, '/') ? $path : '/'.$path);
    }

    private static function describe(?string $host, ?int $port, string $path): string
    {
        return ($host ?? '*').($port !== null ? ':'.$port : '').$path;
    }

    /** Den Namen eines fremden Senders sieht nur der Betrieb, alle anderen erfahren nur, dass es einen gibt. */
    private function stationName(Station $other, User $user): string
    {
        return $user->isOperator() ? \sprintf('„%s“', $other->name()) : 'einem anderen Sender der Plattform';
    }

    /** @return list<CustomHost> */
    private function hosts(Station $station): array
    {
        /** @var list<CustomHost> */
        return $this->em->getRepository(CustomHost::class)->findBy(['station' => $station], ['host' => 'ASC']);
    }

    /** @return list<HostAlias> */
    private function aliases(Station $station): array
    {
        /** @var list<HostAlias> */
        return $this->em->getRepository(HostAlias::class)->findBy(['station' => $station], ['host' => 'ASC', 'port' => 'ASC', 'path' => 'ASC']);
    }

    private function findHost(Station $station, string $id): CustomHost
    {
        $host = Uuid::isValid($id) ? $this->em->getRepository(CustomHost::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$host instanceof CustomHost) {
            throw ApiException::notFound('Diese Domain gibt es bei diesem Sender nicht. Lade die Seite neu.');
        }

        return $host;
    }
}
