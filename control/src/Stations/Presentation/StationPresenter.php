<?php

declare(strict_types=1);

namespace App\Stations\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;

final readonly class StationPresenter
{
    public function __construct(private PlatformConfig $platform, private SettingsRegistry $settings)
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
            'source_codec' => $station->sourceCodec(),
            'source_bitrate' => $station->sourceBitrate(),
            'source_format_mismatch' => $station->sourceFormatMismatch(),
            'detected_format' => $station->detectedFormat(),
            'harbor_port' => $station->harborPort(),
            'alert_emails' => $station->alertEmails(),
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
        $urls = [];
        foreach ($this->channels() as $key => $label) {
            $urls[] = ['channel' => $key, 'label' => $label, 'url' => $this->platform->streamUrl($station->slug(), $template->slug(), $key)];
        }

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
            'url' => $this->platform->streamUrl($station->slug(), $template->slug()),
            'playlists' => [
                'm3u' => $this->platform->streamUrl($station->slug(), $template->slug().'.m3u'),
                'pls' => $this->platform->streamUrl($station->slug(), $template->slug().'.pls'),
            ],
            'urls' => $urls,
        ];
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
