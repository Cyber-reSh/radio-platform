<?php

declare(strict_types=1);

namespace App\Stations\Presentation;

use App\Accounts\Domain\User;
use App\Player\Application\PlayerTargets;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Infrastructure\Crypto;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\OwnStreams;
use App\Stations\Application\StationAccess;
use App\Stations\Application\StationFactory;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class StationController
{
    public function __construct(
        private \App\Stations\Application\TargetGuard $targets,
        private EntityManagerInterface $em,
        private StationAccess $access,
        private StationFactory $factory,
        private StationPresenter $presenter,
        private PlayerTargets $players,
        private AuditRecorder $audit,
        private Crypto $crypto,
        private PlatformConfig $platform,
        private ClockInterface $clock,
        private OwnStreams $ownStreams,
        private \App\Delivery\Application\HlsDelivery $hls,
    ) {
    }

    #[Route('/api/stations', name: 'api_stations_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['stations' => array_map($this->presenter->summary(...), $this->access->visibleStations($user))]);
    }

    #[Route('/api/stations', name: 'api_stations_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $input = JsonInput::of($request);
        $station = $this->factory->create(
            $input->requiredString('slug', 'Kürzel', 40),
            $input->requiredString('name', 'Name', 120),
            $user,
        );
        $this->em->flush();

        return new JsonResponse($this->presenter->detail($station), 201);
    }

    #[Route('/api/stations/{slug}', name: 'api_stations_show', methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        return new JsonResponse($this->presenter->detail($this->access->view($slug)));
    }

    #[Route('/api/stations/{slug}', name: 'api_stations_update', methods: ['PATCH'])]
    public function update(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $changes = [];

        if ($input->has('name')) {
            $station->rename($input->requiredString('name', 'Name', 120));
            $changes[] = 'name';
        }
        if ($input->has('source_mode') || $input->has('source_protocol') || $input->has('pull_url')) {
            $mode = $input->choice('source_mode', 'Art der Zuspielung', [Station::SOURCE_PUSH, Station::SOURCE_PULL], false) ?? $station->sourceMode();
            $protocol = $input->choice('source_protocol', 'Protokoll', [Station::PROTOCOL_ICECAST, Station::PROTOCOL_SHOUTCAST], false) ?? $station->sourceProtocol();
            $pullUrl = $input->has('pull_url') ? $input->string('pull_url', 'Adresse des Streams', false, 500) : $station->pullUrl();
            if ($mode === Station::SOURCE_PULL) {
                $this->requirePullUrl($pullUrl, 'pull_url');
            }
            $station->configureSource($mode, $protocol, $pullUrl);
            $changes[] = 'source';
        }
        if ($input->has('reserve_mode') || $input->has('reserve_pull_url')) {
            $mode = $input->choice('reserve_mode', 'Reservequelle', Station::RESERVE_MODES, false) ?? $station->reserveMode();
            $pullUrl = $input->has('reserve_pull_url') ? $input->string('reserve_pull_url', 'Adresse der Reservequelle', false, 500) : $station->reservePullUrl();
            if ($mode === Station::RESERVE_PULL) {
                $this->requirePullUrl($pullUrl, 'reserve_pull_url');
                if ($this->ownStreams->contains($station, (string) $pullUrl)) {
                    throw ApiException::invalid('Das ist der eigene Stream dieses Senders. Fällt die Zuspielung aus, käme darüber nur zurück, was der Sender selbst gerade ausgibt. Trag die Adresse eines anderen Streams ein.', ['reserve_pull_url' => 'Der eigene Stream taugt nicht als Reserve.']);
                }
            }
            $station->configureReserve($mode, $pullUrl);
            if ($mode === Station::RESERVE_PUSH && $station->reservePasswordEncrypted() === null) {
                $station->setReservePasswordEncrypted($this->crypto->encrypt(Crypto::randomSecret()));
            }
            $changes[] = 'reserve';
        }
        if ($input->has('source_codec') || $input->has('source_bitrate')) {
            $codec = $input->choice('source_codec', 'Format der Zuspielung', Station::CODECS, false) ?? $station->sourceCodec();
            $bitrate = $input->has('source_bitrate') ? $input->int('source_bitrate', 'Bitrate der Zuspielung', false, 16, 512) : $station->sourceBitrate();
            $station->declareSourceFormat($codec, $bitrate);
            $changes[] = 'source_format';
        }
        if ($input->has('alert_emails')) {
            $emails = [];
            foreach ($input->stringList('alert_emails', 'Kontakte für Alarme') as $email) {
                $email = mb_strtolower($email);
                if (filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
                    throw ApiException::invalid(sprintf('„%s“ ist keine gültige E-Mail-Adresse.', $email), ['alert_emails' => sprintf('„%s“ ist ungültig.', $email)]);
                }
                $emails[] = $email;
            }
            if (\count($emails) > 10) {
                throw ApiException::invalid('Höchstens 10 Kontakte für Alarme.', ['alert_emails' => 'Höchstens 10 Einträge.']);
            }
            $station->setAlertEmails(array_values(array_unique($emails)));
            $changes[] = 'alert_emails';
        }
        if ($input->has('ingest_plain_allowed')) {
            $station->setIngestPlainAllowed($input->bool('ingest_plain_allowed', 'Zuspielung ohne TLS erlauben'));
            $changes[] = 'ingest_plain_allowed';
        }
        if ($input->has('hls_enabled')) {
            $hlsEnabled = $input->bool('hls_enabled', 'HLS');
            if ($hlsEnabled && !$this->hls->available()) {
                throw ApiException::invalid('HLS ist auf dieser Plattform noch nicht eingerichtet: Der Schlüssel für die Links fehlt. Der Betreiber rollt die Plattform neu aus (deploy.sh erzeugt HLS_SIGNING_KEY in der .env), danach lässt sich HLS einschalten.', ['hls_enabled' => 'Der Schlüssel für HLS fehlt auf der Plattform.']);
            }
            $station->setHlsEnabled($hlsEnabled);
            $changes[] = 'hls_enabled';
        }
        if ($input->has('enabled')) {
            $this->access->requireOperator();
            $station->setEnabled($input->bool('enabled', 'Sender aktiv'));
            $changes[] = 'enabled';
        }

        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.updated', 'station', $station->slug(), ['fields' => $changes]);
        $this->em->flush();

        return new JsonResponse($this->presenter->detail($station));
    }

    #[Route('/api/stations/{slug}/connection', name: 'api_stations_connection', methods: ['GET'])]
    public function connection(string $slug): JsonResponse
    {
        $station = $this->access->manage($slug);

        $legacyHost = $this->platform->ingestLegacyHostFor($station->slug());

        return new JsonResponse([
            // Icecast-Sendeprogramme: Adresse des Senders mit TLS auf 443, ohne TLS auf INGEST_LEGACY_PORT.
            'ingest' => ['host' => $this->platform->ingestHostFor($station->slug()), 'port' => 443, 'tls' => true],
            // Ohne TLS geht das Quellpasswort lesbar übers Netz: Die Adresse gibt es nur, wenn der Sender das erlaubt.
            'ingest_legacy' => $legacyHost === null || !$station->isIngestPlainAllowed() ? null : ['host' => $legacyHost, 'port' => $this->platform->ingestLegacyPort, 'tls' => false],
            'ingest_plain_available' => $legacyHost !== null,
            'ingest_plain_allowed' => $station->isIngestPlainAllowed(),
            // Ports des Senders direkt am Server, nur wenn ENCODER_PORTS_PUBLIC sie freigibt (Shoutcast v1 braucht sie).
            'direct' => $this->platform->encoderPortsPublic ? ['host' => $this->platform->ingestHost, 'port' => $station->harborPort(), 'shoutcast_port' => $station->harborPort() + 1] : null,
            'host' => $this->platform->ingestHost,
            'port' => $station->harborPort(),
            'shoutcast_port' => $station->harborPort() + 1,
            'mount' => Station::SOURCE_MOUNT,
            'user' => 'source',
            'password' => $this->crypto->decrypt($station->sourcePasswordEncrypted()),
            'protocol' => $station->sourceProtocol(),
            'source_mode' => $station->sourceMode(),
            // Die Reserve nutzt Adresse und Port der Zuspielung und unterscheidet sich in Einhängepunkt und Passwort.
            'reserve' => $station->reserveMode() !== Station::RESERVE_PUSH ? null : [
                'mount' => Station::RESERVE_MOUNT,
                'user' => 'source',
                'password' => $this->crypto->decrypt((string) $station->reservePasswordEncrypted()),
            ],
        ]);
    }

    #[Route('/api/stations/{slug}/source-password', name: 'api_stations_source_password', methods: ['POST'])]
    public function regeneratePassword(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $password = Crypto::randomSecret();
        $station->setSourcePasswordEncrypted($this->crypto->encrypt($password));
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.source_password_changed', 'station', $station->slug());
        $this->em->flush();

        return new JsonResponse(['password' => $password, 'message' => 'Das neue Passwort gilt ab sofort. Trag es im Sendeprogramm ein; die laufende Verbindung bleibt bis zum nächsten Neuverbinden bestehen.']);
    }

    #[Route('/api/stations/{slug}/reserve-password', name: 'api_stations_reserve_password', methods: ['POST'])]
    public function regenerateReservePassword(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        if ($station->reserveMode() !== Station::RESERVE_PUSH) {
            throw ApiException::conflict('reserve_without_access', 'Dieser Sender hat gerade keinen Zugang für eine Reservequelle. Richte sie im Reiter „Zuspielung“ als Sendeprogramm ein, dann gibt es ein Passwort.');
        }
        $password = Crypto::randomSecret();
        $station->setReservePasswordEncrypted($this->crypto->encrypt($password));
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.reserve_password_changed', 'station', $station->slug());
        $this->em->flush();

        return new JsonResponse(['password' => $password, 'message' => 'Das neue Passwort der Reservequelle gilt ab sofort. Trag es in ihrem Sendeprogramm ein; die Zuspielung behält ihr Passwort.']);
    }

    #[Route('/api/stations/{slug}/streams', name: 'api_stations_streams', methods: ['GET'])]
    public function streams(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        $streams = $station->streams();
        usort($streams, static fn (StationStream $a, StationStream $b) => $a->template()->sort() <=> $b->template()->sort());

        $players = $this->players->namesByStream($station);

        return new JsonResponse([
            'streams' => array_map(fn (StationStream $s): array => $this->presenter->stream($s) + ['players' => $players[$s->template()->slug()] ?? []], $streams),
            'channels' => $this->presenter->channels(),
        ]);
    }

    #[Route('/api/stations/{slug}/streams/{template}', name: 'api_stations_stream_update', methods: ['PATCH'])]
    public function updateStream(string $slug, string $template, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $stream = $station->stream($template);
        if ($stream === null) {
            throw ApiException::notFound(sprintf('Den Stream „%s“ hat dieser Sender nicht.', $template));
        }
        $input = JsonInput::of($request);
        if ($input->has('enabled')) {
            $enabled = $input->bool('enabled', 'Stream aktiv');
            $players = $stream->isEnabled() && !$enabled ? $this->players->namesByStream($station)[$template] ?? [] : [];
            if ($players !== [] && !$input->bool('confirm_players', 'Folgen für Player bestätigt')) {
                throw ApiException::conflict('stream_used_by_players', sprintf('Diesen Stream spielen noch Player: %s. Sie wechseln danach auf einen anderen eingeschalteten Stream; gibt es keinen, bleiben sie stumm. Lade die Seite neu und bestätige das Abschalten.', PlayerTargets::quoted($players)), ['players' => $players]);
            }
            $stream->setEnabled($enabled);
        }
        if ($input->has('delivery_mode')) {
            $stream->setDeliveryMode((string) $input->choice('delivery_mode', 'Auslieferung', StationStream::DELIVERY_MODES));
        }
        if ($input->has('shoutcast')) {
            $stream->setShoutcast($input->bool('shoutcast', 'Shoutcast-kompatibel'));
        }
        $station->touch($this->clock->now());
        $this->audit->record($user, 'station.stream_updated', 'station', $station->slug(), ['stream' => $template, 'enabled' => $stream->isEnabled(), 'delivery_mode' => $stream->deliveryMode(), 'shoutcast' => $stream->isShoutcast()]);
        $this->em->flush();

        return new JsonResponse($this->presenter->stream($stream));
    }

    /** Prüft eine Adresse, die der Encoder abholen soll; `$field` ist das Feld in der Anfrage, an dem die Meldung steht. */
    private function requirePullUrl(?string $url, string $field): void
    {
        if ($url === null || !preg_match('~^https?://[^\s/]+~i', $url)) {
            throw ApiException::invalid('Für das Abholen braucht es die Adresse des bestehenden Streams, beginnend mit http:// oder https://.', [$field => 'Adresse mit http:// oder https://']);
        }
        if (($problem = $this->targets->urlProblem($url)) !== null) {
            throw ApiException::invalid($problem, [$field => $problem]);
        }
    }
}
