<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Twig\Environment;

/**
 * Plan für die Überbrückung bei einem Neustart des Encoders: je Stream ein Ausweich-Mount in Icecast, den der Speiser im
 * Icecast-Container mit Stille im Format des Streams versorgt. Der Plan nennt die Formate (mit dem Skript, das der
 * encoder-agent einmal je Format aufruft) und die Mounts, die ein Format nutzen.
 */
final readonly class StandbyPlan
{
    public function __construct(
        private SettingsRegistry $settings,
        private Environment $twig,
    ) {
    }

    /**
     * @param list<Station> $stations die eingeschalteten Sender
     *
     * @return array{prefix: string, max_hold_seconds: int, formats: list<array{key: string, script: string, content_type: string}>, mounts: list<array{mount: string, format: string}>}
     */
    public function payload(array $stations): array
    {
        $formats = [];
        $mounts = [];
        if ($this->settings->get('encoder.standby_enabled') === true) {
            $seconds = $this->settings->int('encoder.standby_silence_seconds');
            foreach ($stations as $station) {
                foreach ($station->streams() as $stream) {
                    if (!$stream->isEnabled()) {
                        continue;
                    }
                    $script = $this->twig->render('encoder/standby.liq.twig', ['encoder' => self::encoder($stream), 'seconds' => $seconds]);
                    $key = ScriptRenderer::hash($script);
                    $formats[$key] = ['key' => $key, 'script' => $script, 'content_type' => $stream->template()->contentType()];
                    $mounts[$stream->mount()] = ['mount' => $stream->mount(), 'format' => $key];
                }
            }
        }
        ksort($formats);
        ksort($mounts);

        return [
            'prefix' => $this->settings->string('encoder.standby_mount_prefix'),
            'max_hold_seconds' => $this->settings->int('encoder.standby_max_hold_seconds'),
            'formats' => array_values($formats),
            'mounts' => array_values($mounts),
        ];
    }

    /**
     * Derselbe Encoder wie im Skript des Senders, damit die Stille zum Strom passt, den die Hörer gerade dekodieren. Ein
     * durchgereichter Stream bekommt das Format seines Ersatzprogramms.
     */
    private static function encoder(StationStream $stream): string
    {
        return $stream->isPassthrough()
            ? ScriptRenderer::passthroughFileEncoder($stream->effectiveBitrate(), $stream->template()->samplerate())
            : ScriptRenderer::encoder($stream->template());
    }
}
