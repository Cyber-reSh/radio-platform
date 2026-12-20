<?php

declare(strict_types=1);

namespace App\Encoder\Presentation;

use App\Accounts\Domain\User;
use App\Encoder\Domain\RelayOutput;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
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
 * Weitergabe eines Streams an fremde Server, etwa an einen bestehenden Shoutcast-Server eines Partners.
 */
final readonly class RelayOutputController
{
    private const HOST_PATTERN = '~^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$~';

    public function __construct(
        private \App\Stations\Application\TargetGuard $targets,
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
        private Crypto $crypto,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/relays', name: 'api_relays_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->manage($slug);

        return new JsonResponse(['relays' => array_map(static fn (RelayOutput $r) => $r->toArray(), $this->relays($station))]);
    }

    #[Route('/api/stations/{slug}/relays', name: 'api_relays_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        [$template, $protocol, $host, $port, $mount, $username, $label] = $this->fields($station, $input, null);
        $password = $input->requiredString('password', 'Passwort', 255, 1);

        $relay = new RelayOutput($station, $template, $protocol, $host, $port, $mount, $username, $this->crypto->encrypt($password), $label);
        $this->em->persist($relay);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.relay_created', 'station', $station->slug(), ['protocol' => $protocol, 'host' => $host, 'port' => $port, 'stream' => $template->slug()]);
        $this->em->flush();

        return new JsonResponse($relay->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/relays/{id}', name: 'api_relays_update', methods: ['PATCH'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $relay = $this->find($station, $id);
        $input = JsonInput::of($request);
        [$template, $protocol, $host, $port, $mount, $username, $label] = $this->fields($station, $input, $relay);
        $password = $input->string('password', 'Passwort', false, 255);
        $relay->update($template, $protocol, $host, $port, $mount, $username, $password !== null && $password !== '' ? $this->crypto->encrypt($password) : null, $label);
        if ($input->has('enabled')) {
            $relay->setEnabled($input->bool('enabled', 'Senden an den fremden Server'));
        }
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.relay_updated', 'station', $station->slug(), ['host' => $host, 'port' => $port, 'enabled' => $relay->isEnabled()]);
        $this->em->flush();

        return new JsonResponse($relay->toArray());
    }

    #[Route('/api/stations/{slug}/relays/{id}', name: 'api_relays_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $relay = $this->find($station, $id);
        $this->em->remove($relay);
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.relay_deleted', 'station', $station->slug(), ['host' => $relay->host(), 'port' => $relay->port()]);
        $this->em->flush();

        return new JsonResponse(['message' => sprintf('%s:%d bekommt den Stream nicht mehr.', $relay->host(), $relay->port())]);
    }

    /**
     * @return array{0: \App\Stations\Domain\StreamTemplate, 1: string, 2: string, 3: int, 4: ?string, 5: ?string, 6: ?string}
     */
    private function fields(Station $station, JsonInput $input, ?RelayOutput $current): array
    {
        $required = $current === null;
        $streamSlug = $input->string('stream', 'Stream', $required, 40) ?? $current?->template()->slug();
        $stream = $station->stream((string) $streamSlug);
        if ($stream === null) {
            throw ApiException::invalid(sprintf('Den Stream „%s“ hat dieser Sender nicht. Wähle einen Stream aus der Liste.', $streamSlug), ['stream' => 'Unbekannter Stream.']);
        }
        $protocol = $input->choice('protocol', 'Protokoll', RelayOutput::PROTOCOLS, $required) ?? (string) $current?->protocol();
        $host = $input->string('host', 'Server', $required, 253) ?? (string) $current?->host();
        if (preg_match(self::HOST_PATTERN, $host) !== 1 && filter_var($host, \FILTER_VALIDATE_IP) === false) {
            throw ApiException::invalid(sprintf('„%s“ ist kein gültiger Servername. Trag einen Namen wie stream.example.org oder eine IP-Adresse ein, ohne http:// und ohne Port.', $host), ['host' => 'Ungültiger Servername.']);
        }
        if (($problem = $this->targets->problem($host)) !== null) {
            throw ApiException::invalid($problem, ['host' => $problem]);
        }
        $port = $input->int('port', 'Port', $required, 1, 65535) ?? (int) $current?->port();
        $mount = null;
        $username = null;
        if ($protocol === 'icecast') {
            $mount = $input->string('mount', 'Mount', false, 255) ?? $current?->mount();
            if ($mount === null || preg_match('~^/[A-Za-z0-9._/-]+$~', $mount) !== 1) {
                throw ApiException::invalid('Für Icecast braucht der fremde Server einen Einhängepunkt (Mount) wie /live oder /sender.mp3.', ['mount' => 'Einhängepunkt mit / am Anfang.']);
            }
            $username = $input->string('username', 'Benutzer', false, 100) ?? $current?->username() ?? 'source';
        }
        $label = $input->has('label') ? $input->string('label', 'Bezeichnung', false, 120) : $current?->label();

        return [$stream->template(), $protocol, $host, $port, $mount, $username, $label !== '' ? $label : null];
    }

    /** @return list<RelayOutput> */
    private function relays(Station $station): array
    {
        /** @var list<RelayOutput> */
        return $this->em->getRepository(RelayOutput::class)->findBy(['station' => $station], ['id' => 'ASC']);
    }

    private function find(Station $station, string $id): RelayOutput
    {
        $relay = Uuid::isValid($id) ? $this->em->getRepository(RelayOutput::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$relay instanceof RelayOutput) {
            throw ApiException::notFound('Diesen fremden Server gibt es bei diesem Sender nicht. Lade die Seite neu.');
        }

        return $relay;
    }
}
