<?php

declare(strict_types=1);

namespace App\Stations\Presentation;

use App\Delivery\Application\HlsDelivery;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;

final readonly class StationPresenter
{
    public function __construct(private PlatformConfig $platform, private SettingsRegistry $settings, private HlsDelivery $hls)
    {
    }

    /** @return array<string, mixed> */
    public function summary(Station $station): array
    {
        return [
            'slug' => $station->slug(),
            'name' => $station->name(),
            'enabled' => $station->isEnabled(),
            'source_mode' => $station->sourceMode(),
            'streams' => \count(array_filter($station->streams(), static fn (StationStream $s) => $s->isEnabled())),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Station $station): array
    {
        return $this->summary($station) + [
            'source_protocol' => $station->sourceProtocol(),
            'pull_url' => $station->pullUrl(),
            'reserve_mode' => $station->reserveMode(),
            'reserve_pull_url' => $station->reservePullUrl(),
            'source_codec' => $station->sourceCodec(),
            'source_bitrate' => $station->sourceBitrate(),
            'source_format_mismatch' => $station->sourceFormatMismatch(),
            'detected_format' => $station->detectedFormat(),
            'harbor_port' => $station->harborPort(),
            'alert_emails' => $station->alertEmails(),
            // HLS mit wechselnder Qualität: Schalter des Senders, ob die Plattform es ausliefern kann, und die Hauptliste.
            'hls' => ['enabled' => $station->isHlsEnabled(), 'available' => $this->hls->available(), 'url' => $this->hls->masterUrl($station)],
            'fallback' => $station->fallbackOriginalName() === null ? null : [
                'name' => $station->fallbackOriginalName(),
                'updated_at' => $station->fallbackUpdatedAt()?->format(\DATE_ATOM),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function stream(StationStream $stream): array
    {
        $template = $stream->template();
        $station = $stream->station();
        $slug = $station->slug();
        $urls = [];
        foreach ($this->channels() as $key => $label) {
            $urls[] = ['channel' => $key, 'label' => $label, 'url' => $this->platform->outStreamUrl($slug, $template->slug()).'?src='.rawurlencode($key)];
        }
        $sid = $this->shoutcastSid($stream);

        return [
            'template' => $template->slug(),
            'name' => $template->name(),
            'mount' => $stream->mount(),
            'codec' => $template->codec(),
            'aac_profile' => $template->aacProfile(),
            'bitrate' => $stream->effectiveBitrate(),
            'passthrough' => $stream->isPassthrough(),
            'enabled' => $stream->isEnabled(),
            'delivery_mode' => $stream->deliveryMode(),
            // Hörer-Adresse des Senders; HTTP ohne TLS für ältere Internetradios und Empfänger.
            'url' => $this->platform->outStreamUrl($slug, $template->slug()),
            'url_http' => $this->platform->outStreamUrl($slug, $template->slug(), 'http'),
            'playlists' => [
                'm3u' => $this->platform->outStreamUrl($slug, $template->slug().'.m3u'),
                'pls' => $this->platform->outStreamUrl($slug, $template->slug().'.pls'),
            ],
            // Bisherige Adressen unter dem Plattform-Host; manche Werkzeuge und Verzeichnisse kennen nur sie.
            'legacy' => [
                'url' => $this->platform->streamUrl($slug, $template->slug()),
                'm3u' => $this->platform->streamUrl($slug, $template->slug().'.m3u'),
                'pls' => $this->platform->streamUrl($slug, $template->slug().'.pls'),
            ],
            'shoutcast' => $stream->isShoutcast(),
            'shoutcast_urls' => $sid === null ? null : [
                'sid' => $sid,
                'stream' => $this->platform->outStreamUrl($slug, $sid === 1 ? ';' : 'stream/'.$sid.'/'),
                'stream_http' => $this->platform->outStreamUrl($slug, $sid === 1 ? ';' : 'stream/'.$sid.'/', 'http'),
                'pls' => $this->platform->outStreamUrl($slug, 'listen.pls?sid='.$sid),
                'stats' => $this->platform->outStreamUrl($slug, 'stats?sid='.$sid),
                'seven' => $this->platform->outStreamUrl($slug, '7.html?sid='.$sid),
                'currentsong' => $this->platform->outStreamUrl($slug, 'currentsong?sid='.$sid),
                'played' => $this->platform->outStreamUrl($slug, 'played?sid='.$sid),
            ],
            'urls' => $urls,
        ];
    }

    /**
     * Stream-Nummer bei Shoutcast (sid, ab 1) oder null, wenn der Stream nicht Shoutcast-kompatibel ist. Die Reihenfolge
     * ist dieselbe wie im Verteiler: aktive Shoutcast-Streams des Senders, MP3 zuerst, sonst nach Kürzel.
     */
    private function shoutcastSid(StationStream $stream): ?int
    {
        if (!$stream->isShoutcast() || !$stream->isEnabled()) {
            return null;
        }
        $list = array_values(array_filter($stream->station()->streams(), static fn (StationStream $s): bool => $s->isShoutcast() && $s->isEnabled()));
        usort($list, static fn (StationStream $a, StationStream $b): int => [$a->template()->contentType() !== 'audio/mpeg', $a->template()->slug()] <=> [$b->template()->contentType() !== 'audio/mpeg', $b->template()->slug()]);
        foreach ($list as $index => $item) {
            if ($item === $stream) {
                return $index + 1;
            }
        }

        return null;
    }

    /** @return array<string, string> Schlüssel => Name der Verbreitungswege */
    public function channels(): array
    {
        $channels = [];
        foreach ($this->settings->list('distribution.channels') as $item) {
            [$key, $label] = array_pad(explode('=', $item, 2), 2, '');
            $channels[$key] = $label !== '' ? $label : $key;
        }

        return $channels;
    }
}
