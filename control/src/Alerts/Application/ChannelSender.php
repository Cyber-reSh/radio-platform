<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertChannel;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Shared\Infrastructure\Crypto;
use App\Stations\Application\TargetGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Schickt einen Alarm an ntfy, Telegram oder einen Webhook.
 *
 * Adressen und Token stehen in den Anfragen, deshalb nutzt der Versand einen eigenen HTTP-Client ohne Protokoll
 * (config/services.yaml), und Fehlertexte entstehen hier: Meldungen der Bibliothek enthalten die volle Adresse.
 */
final readonly class ChannelSender
{
    private const NTFY_NORMAL_PRIORITY = 3;
    /** Grenze von Telegram und ntfy für einen Text. */
    private const TEXT_MAX_LENGTH = 3000;

    public function __construct(
        #[Autowire(service: 'app.alert_http_client')]
        private HttpClientInterface $http,
        private Crypto $crypto,
        private TargetGuard $targets,
        private SettingsRegistry $settings,
        private PlatformConfig $platform,
    ) {
    }

    /** Grund, warum der Alarm nicht ankam, sonst null. */
    public function send(AlertChannel $channel, AlertNotice $notice): ?string
    {
        try {
            $config = $this->config($channel);
        } catch (\RuntimeException) {
            return 'Die Zugangsdaten dieses Kanals lassen sich nicht mehr lesen. Entferne den Kanal und lege ihn neu an.';
        }
        $link = \sprintf('https://%s/stations/%s/live', $this->platform->appHost, $channel->station()->slug());
        $text = mb_strimwidth($notice->message, 0, self::TEXT_MAX_LENGTH, '…');

        return match ($channel->type()) {
            AlertChannel::TYPE_NTFY => $this->post($channel, $config['server'].'/', [
                'topic' => $config['topic'],
                'title' => $notice->title,
                'message' => $text,
                'priority' => $notice->isAlarm() ? $this->settings->int('alerts.ntfy_alarm_priority') : self::NTFY_NORMAL_PRIORITY,
                'tags' => [$notice->isAlarm() ? 'rotating_light' : ($notice->isAllClear() ? 'white_check_mark' : 'warning')],
                'click' => $link,
            ], ($config['token'] ?? '') !== '' ? ['Authorization' => 'Bearer '.$config['token']] : []),
            AlertChannel::TYPE_TELEGRAM => $this->post($channel, \sprintf('%s/bot%s/sendMessage', rtrim($this->settings->string('alerts.telegram_api_url'), '/'), $config['bot_token']), [
                'chat_id' => $config['chat_id'],
                'text' => $notice->title."\n".$text."\n".$link,
            ]),
            default => $this->post($channel, $config['url'], [
                'event' => $notice->kind,
                'station' => ['slug' => $channel->station()->slug(), 'name' => $channel->station()->name()],
                'title' => $notice->title,
                'message' => $text,
                'occurred_at' => $notice->at->format(\DATE_ATOM),
                'url' => $link,
            ], signature: $config['secret'] ?? ''),
        };
    }

    /** Wohin der Kanal schickt, ohne Token und ohne den Pfad eines Webhooks. */
    public function target(AlertChannel $channel): string
    {
        try {
            $config = $this->config($channel);
        } catch (\RuntimeException) {
            return 'nicht mehr lesbar';
        }

        return match ($channel->type()) {
            AlertChannel::TYPE_NTFY => preg_replace('~^https?://~', '', $config['server']).'/'.$config['topic'],
            AlertChannel::TYPE_TELEGRAM => $config['chat_id'],
            default => (string) parse_url($config['url'], \PHP_URL_HOST),
        };
    }

    /** @return array<string, string> */
    private function config(AlertChannel $channel): array
    {
        /** @var array<string, string> */
        return (array) json_decode($this->crypto->decrypt($channel->configEncrypted()), true);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function post(AlertChannel $channel, string $url, array $body, array $headers = [], string $signature = ''): ?string
    {
        $host = trim((string) parse_url($url, \PHP_URL_HOST), '[]');
        [$problem, $address] = $this->targets->connection($host);
        if ($problem !== null) {
            return $problem;
        }
        $json = json_encode($body, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
        if ($signature !== '') {
            $headers['X-Radio-Signature'] = 'sha256='.hash_hmac('sha256', $json, $signature);
        }
        $timeout = $this->settings->int('alerts.channel_timeout_seconds');
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => $headers + ['Content-Type' => 'application/json', 'User-Agent' => 'radio-platform'],
                'body' => $json,
                'timeout' => $timeout,
                'max_duration' => $timeout,
                'max_redirects' => 0,
                'resolve' => $address !== null ? [$host => $address] : [],
            ]);
            $status = $response->getStatusCode();
            $error = $status >= 200 && $status < 300 ? null : $this->refusal($channel->type(), $host, $status, $response);
            $response->cancel();

            return $error;
        } catch (TimeoutExceptionInterface) {
            return \sprintf('%s hat innerhalb von %d Sekunden nicht geantwortet.', $host, $timeout);
        } catch (ExceptionInterface) {
            return \sprintf('Die Plattform hat %s nicht erreicht. Prüfe die Adresse und ob der Server läuft.', $host);
        }
    }

    private function refusal(string $type, string $host, int $status, ResponseInterface $response): string
    {
        // Nur die Antwort von Telegram wird gelesen; ein fremder Webhook könnte beliebig viel schicken.
        $reason = '';
        if ($type === AlertChannel::TYPE_TELEGRAM) {
            try {
                $reason = (string) ($response->toArray(false)['description'] ?? '');
            } catch (ExceptionInterface) {
                // Ohne lesbare Antwort entscheidet der Statuscode.
            }
        }

        return match (true) {
            $status >= 300 && $status < 400 => \sprintf('%s leitet weiter. Trag die Adresse ein, bei der die Weiterleitung endet.', $host),
            $status === 429 => \sprintf('%s hat zu viele Meldungen bekommen und nimmt gerade keine an.', $host),
            $type === AlertChannel::TYPE_TELEGRAM && ($status === 401 || $status === 404) => 'Telegram kennt das Bot-Token nicht. Hol dir bei @BotFather das aktuelle Token und lege den Kanal neu an.',
            $type === AlertChannel::TYPE_TELEGRAM && $status === 403 => 'Der Bot darf in diesem Chat nicht schreiben. Öffne den Bot in Telegram und tippe auf „Start“, oder füge ihn der Gruppe hinzu.',
            $type === AlertChannel::TYPE_TELEGRAM && str_contains($reason, 'chat not found') => 'Telegram kennt die Chat-ID nicht. Schreib dem Bot zuerst eine Nachricht und prüfe die Zahl.',
            $type === AlertChannel::TYPE_NTFY && ($status === 401 || $status === 403) => \sprintf('%s lässt das Schreiben in dieses Thema nicht zu. Prüfe das Zugriffstoken und seine Rechte.', $host),
            default => \sprintf('%s hat den Alarm abgelehnt (HTTP %d).', $host, $status),
        };
    }
}
