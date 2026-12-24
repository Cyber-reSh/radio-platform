<?php

declare(strict_types=1);

namespace App\Alerts\Presentation;

use App\Accounts\Domain\User;
use App\Alerts\Application\AlertChannels;
use App\Alerts\Application\ChannelSender;
use App\Alerts\Application\SourceDownCheck;
use App\Alerts\Domain\AlertChannel;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Application\TargetGuard;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Kanäle, über die Alarme eines Senders neben der Mail rausgehen. Zugangsdaten nimmt die Schnittstelle an und gibt sie
 * nie wieder heraus.
 */
final readonly class AlertChannelController
{
    private const HOST_PATTERN = '~^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$~i';
    private const URL_MAX_LENGTH = 2000;

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AlertChannels $channels,
        private ChannelSender $sender,
        private SourceDownCheck $alerts,
        private TargetGuard $targets,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private Crypto $crypto,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/alert-channels', name: 'api_alert_channels_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->manage($slug);

        return new JsonResponse([
            'channels' => array_map($this->present(...), $this->channels->of($station)),
            'ntfy_server' => $this->settings->string('alerts.ntfy_server'),
        ]);
    }

    #[Route('/api/stations/{slug}/alert-channels', name: 'api_alert_channels_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $max = $this->settings->int('alerts.max_channels');
        if (\count($this->channels->of($station)) >= $max) {
            throw ApiException::conflict('too_many_channels', \sprintf('Ein Sender kann höchstens %d Kanäle für Alarme haben. Entferne zuerst einen anderen.', $max));
        }
        $input = JsonInput::of($request);
        $type = (string) $input->choice('type', 'Dienst', AlertChannel::TYPES);
        $config = match ($type) {
            AlertChannel::TYPE_NTFY => $this->ntfy($input),
            AlertChannel::TYPE_TELEGRAM => $this->telegram($input),
            default => $this->webhook($input),
        };
        $label = $input->string('label', 'Bezeichnung', false, 120);
        $channel = new AlertChannel($station, $type, $label !== '' ? $label : null, $this->crypto->encrypt(json_encode($config, \JSON_THROW_ON_ERROR)), $this->clock->now());
        $this->em->persist($channel);
        $this->audit->record($user, 'station.alert_channel_added', 'station', $station->slug(), ['type' => $type, 'label' => $channel->label()]);
        $this->em->flush();

        return new JsonResponse($this->present($channel), 201);
    }

    #[Route('/api/stations/{slug}/alert-channels/{id}', name: 'api_alert_channels_update', methods: ['PATCH'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $channel = $this->find($station, $id);
        $channel->setEnabled(JsonInput::of($request)->bool('enabled', 'Alarme über diesen Kanal'));
        $this->audit->record($user, 'station.alert_channel_updated', 'station', $station->slug(), ['type' => $channel->type(), 'label' => $channel->label(), 'enabled' => $channel->isEnabled()]);
        $this->em->flush();

        return new JsonResponse($this->present($channel));
    }

    #[Route('/api/stations/{slug}/alert-channels/{id}', name: 'api_alert_channels_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $channel = $this->find($station, $id);
        $target = $this->sender->target($channel);
        $this->em->remove($channel);
        $this->audit->record($user, 'station.alert_channel_removed', 'station', $station->slug(), ['type' => $channel->type(), 'label' => $channel->label()]);
        $this->em->flush();

        return new JsonResponse(['message' => \sprintf('Über %s kommen keine Alarme mehr.', $target)]);
    }

    /** Schickt sofort einen Testalarm, damit die Oberfläche das Ergebnis zeigen kann. */
    #[Route('/api/stations/{slug}/alert-channels/{id}/test', name: 'api_alert_channels_test', methods: ['POST'])]
    public function test(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $channel = $this->find($station, $id);
        $error = $this->sender->send($channel, $this->alerts->testNotice($station));
        $channel->recordResult($error, $this->clock->now());
        $this->audit->record($user, 'station.alert_channel_tested', 'station', $station->slug(), ['type' => $channel->type(), 'label' => $channel->label(), 'delivered' => $error === null]);
        $this->em->flush();
        if ($error !== null) {
            throw new ApiException(502, 'channel_failed', $error);
        }

        return new JsonResponse([
            'message' => \sprintf('Der Testalarm ist bei %s angekommen. Erscheint er nicht auf dem Handy, prüfe dort die Mitteilungen der App.', $this->sender->target($channel)),
            'channel' => $this->present($channel),
        ]);
    }

    /** @return array<string, string> */
    private function ntfy(JsonInput $input): array
    {
        $server = $input->string('server', 'Server', false, self::URL_MAX_LENGTH);
        $server = rtrim($server !== null && $server !== '' ? $server : $this->settings->string('alerts.ntfy_server'), '/');
        $this->checkUrl('server', $server);
        $topic = $input->requiredString('topic', 'Thema', 64);
        if (preg_match('~^[A-Za-z0-9_-]{1,64}$~', $topic) !== 1) {
            throw ApiException::invalid('Das Thema darf nur Buchstaben, Ziffern, Bindestriche und Unterstriche enthalten, höchstens 64 Zeichen.', ['topic' => 'Nur Buchstaben, Ziffern, - und _.']);
        }

        return ['server' => $server, 'topic' => $topic, 'token' => (string) $input->string('token', 'Zugriffstoken', false, 255)];
    }

    /** @return array<string, string> */
    private function telegram(JsonInput $input): array
    {
        $token = $input->requiredString('bot_token', 'Bot-Token', 100);
        if (preg_match('~^\d{5,20}:[A-Za-z0-9_-]{30,60}$~', $token) !== 1) {
            throw ApiException::invalid('Das ist kein Bot-Token. Es besteht aus einer Zahl, einem Doppelpunkt und einer langen Zeichenfolge; du bekommst es in Telegram bei @BotFather.', ['bot_token' => 'Erwartet wird ein Token von @BotFather.']);
        }
        $chat = $input->requiredString('chat_id', 'Chat-ID', 64);
        if (preg_match('~^(-?\d{1,20}|@[A-Za-z0-9_]{4,32})$~', $chat) !== 1) {
            throw ApiException::invalid('Die Chat-ID ist eine Zahl, bei Gruppen mit einem Minus davor. Für einen öffentlichen Kanal geht auch sein Name mit @ am Anfang.', ['chat_id' => 'Erwartet wird eine Zahl oder @kanalname.']);
        }

        return ['bot_token' => $token, 'chat_id' => $chat];
    }

    /** @return array<string, string> */
    private function webhook(JsonInput $input): array
    {
        $url = $input->requiredString('url', 'Adresse', self::URL_MAX_LENGTH);
        $this->checkUrl('url', $url);

        return ['url' => $url, 'secret' => (string) $input->string('secret', 'Geheimnis', false, 255)];
    }

    private function checkUrl(string $field, string $url): void
    {
        $https = $this->settings->get('alerts.channels_require_https') === true;
        $host = trim((string) parse_url($url, \PHP_URL_HOST), '[]');
        $isHost = preg_match(self::HOST_PATTERN, $host) === 1 || filter_var($host, \FILTER_VALIDATE_IP) !== false;
        if (preg_match($https ? '~^https://~i' : '~^https?://~i', $url) !== 1 || !$isHost || filter_var($url, \FILTER_VALIDATE_URL) === false) {
            $message = \sprintf('Die Adresse muss vollständig sein und mit %s beginnen, etwa https://server.example/pfad.', $https ? 'https://' : 'http:// oder https://');
            throw ApiException::invalid($message, [$field => $message]);
        }
        if (($problem = $this->targets->urlProblem($url)) !== null) {
            throw ApiException::invalid($problem, [$field => $problem]);
        }
    }

    /** @return array<string, mixed> */
    private function present(AlertChannel $channel): array
    {
        return [
            'id' => $channel->id()->toRfc4122(),
            'type' => $channel->type(),
            'label' => $channel->label(),
            'target' => $this->sender->target($channel),
            'enabled' => $channel->isEnabled(),
            'last_delivered_at' => $channel->lastDeliveredAt()?->format(\DATE_ATOM),
            'last_failed_at' => $channel->lastFailedAt()?->format(\DATE_ATOM),
            'last_error' => $channel->lastError(),
        ];
    }

    private function find(Station $station, string $id): AlertChannel
    {
        $channel = Uuid::isValid($id) ? $this->em->getRepository(AlertChannel::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$channel instanceof AlertChannel) {
            throw ApiException::notFound('Diesen Kanal gibt es bei diesem Sender nicht mehr. Lade die Seite neu.');
        }

        return $channel;
    }
}
