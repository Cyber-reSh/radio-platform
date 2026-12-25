<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Encoder\Domain\RelayOutput;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Shared\Infrastructure\Crypto;
use App\Sound\Application\SoundParameters;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use App\Stations\Domain\StreamTemplate;
use Doctrine\ORM\EntityManagerInterface;
use Twig\Environment;

/**
 * Erzeugt das Liquidsoap-Skript eines Senders. Es enthält nur Daten des Senders; Geheimnisse der Plattform
 * (Icecast-Passwort, Token für Ereignisse) liest Liquidsoap aus der Umgebung des Encoders.
 */
final readonly class ScriptRenderer
{
    /** Namen der Zeichensätze, wie Liquidsoap sie erwartet. */
    private const CHARSETS = ['ISO-8859-1' => 'ISO-8859-1', 'UTF-8' => 'UTF-8', 'Windows-1252' => 'CP1252'];

    /** AAC-Profile der Plattform und die Namen bei FDK-AAC. */
    private const FDK_AOT = ['lc' => 'mpeg4_aac_lc', 'he' => 'mpeg4_he_aac', 'he_v2' => 'mpeg4_he_aac_v2'];

    public function __construct(
        private \App\Stations\Application\TargetGuard $targets,
        private Environment $twig,
        private SettingsRegistry $settings,
        private Crypto $crypto,
        private EntityManagerInterface $em,
        private PlatformConfig $platform,
        private HlsLadder $hlsLadder,
    ) {
    }

    /**
     * Startet das Ein- oder Ausschalten der Klangbearbeitung den Sender neu? Nur dann, wenn sich dabei das Skript ändert,
     * also wenn ein Stream oder eine Weitergabe die Quelle ohne Bearbeitung unverändert durchreicht.
     */
    public function soundSwitchRestarts(Station $station): bool
    {
        $current = $station->isSoundEnabled();
        try {
            $station->setSoundEnabled(true);
            $on = self::hash($this->render($station));
            $station->setSoundEnabled(false);
            $off = self::hash($this->render($station));
        } finally {
            $station->setSoundEnabled($current);
        }

        return $on !== $off;
    }

    public function render(Station $station): string
    {
        $streams = array_values(array_filter($station->streams(), static fn (StationStream $s) => $s->isEnabled()));
        usort($streams, static fn (StationStream $a, StationStream $b) => [$a->template()->sort(), $a->template()->slug()] <=> [$b->template()->sort(), $b->template()->slug()]);

        $outputs = [];
        $passthroughFormat = null;
        foreach ($streams as $stream) {
            $template = $stream->template();
            $passthrough = $stream->isPassthrough();
            if ($passthrough) {
                $passthroughFormat ??= ['bitrate' => $stream->effectiveBitrate(), 'samplerate' => $template->samplerate()];
            }
            $outputs[] = [
                'id' => self::identifier($station->slug().'_'.$template->slug()),
                'mount' => $stream->mount(),
                'name' => $station->name(),
                'description' => $passthrough ? sprintf('MP3 %d kbps', $stream->effectiveBitrate()) : $template->formatLabel(),
                'content_type' => $template->contentType(),
                'encoder' => $passthrough ? '%ffmpeg(format="mp3", %audio.copy)' : self::encoder($template),
                'passthrough' => $passthrough,
            ];
        }

        $relays = [];
        /** @var list<RelayOutput> $relayOutputs */
        $relayOutputs = $this->em->getRepository(RelayOutput::class)->findBy(['station' => $station, 'enabled' => true], ['id' => 'ASC']);
        foreach ($relayOutputs as $index => $relay) {
            // Noch einmal direkt vor dem Verbinden: Ein Name kann seit dem Speichern ins interne Netz zeigen.
            if ($this->targets->problem($relay->host()) !== null) {
                continue;
            }
            $stream = $station->stream($relay->template()->slug());
            $passthrough = $stream?->isPassthrough() ?? false;
            $relays[] = [
                'id' => self::identifier($station->slug().'_relay_'.($index + 1)),
                'protocol' => $relay->protocol(),
                'host' => $relay->host(),
                'port' => $relay->port(),
                'mount' => $relay->mount() ?? '/',
                'user' => $relay->username() ?? 'source',
                'password' => $this->crypto->decrypt($relay->passwordEncrypted()),
                'name' => $station->name(),
                'content_type' => $relay->template()->contentType(),
                'encoder' => $passthrough ? '%ffmpeg(format="mp3", %audio.copy)' : self::encoder($relay->template()),
                'passthrough' => $passthrough,
            ];
            if ($passthrough) {
                $passthroughFormat ??= ['bitrate' => $stream->effectiveBitrate(), 'samplerate' => $relay->template()->samplerate()];
            }
        }

        return $this->twig->render('encoder/station.liq.twig', [
            'slug' => $station->slug(),
            'harbor_port' => $station->harborPort(),
            'main_input' => $this->mainInput($station),
            'reserve_input' => $station->hasReserve() ? $this->reserveInput($station) : null,
            'with_reserve' => $station->hasReserve(),
            'icy_charset' => self::CHARSETS[$this->settings->string('encoder.icy_metadata_charset')] ?? 'ISO-8859-1',
            'metadata_charset' => self::CHARSETS[$this->settings->string('encoder.metadata_charset')] ?? 'UTF-8',
            'source_timeout' => $this->settings->int('encoder.source_timeout_seconds'),
            'silence_after' => $this->settings->int('encoder.silence_after_seconds'),
            'silence_threshold' => $this->settings->int('encoder.silence_threshold_db'),
            'silence_check' => $this->settings->int('encoder.silence_check_seconds'),
            'fallback_reload' => $this->settings->int('encoder.fallback_reload_seconds'),
            'events_timeout' => $this->settings->int('encoder.events_timeout_seconds'),
            'events_retry' => $this->settings->int('encoder.events_retry_seconds'),
            'events_keep_hours' => $this->settings->int('encoder.events_keep_hours'),
            'events_keep_seconds' => $this->settings->int('encoder.events_keep_hours') * 3600,
            'events_keep_count' => $this->settings->int('encoder.events_keep_count'),
            'frame_duration_ms' => $this->settings->int('encoder.frame_duration_ms'),
            'outputs' => $outputs,
            'relays' => $relays,
            'passthrough' => $passthroughFormat,
            'hls' => $station->isHlsEnabled() ? $this->hls($station) : null,
            'sound' => [
                'defaults' => SoundParameters::effective(SoundParameters::defaults()),
                'bounds' => SoundParameters::bounds(),
                'bands' => SoundParameters::BANDS,
                'agc_range_db' => $this->settings->int('sound.agc_range_db'),
                'ramp_step_ms' => $this->settings->int('sound.ramp_step_ms'),
                'preview_bitrate' => $this->settings->int('sound.preview_bitrate'),
                'preview_port' => $this->platform->previewPort($station->harborPort()),
                'preview_mount' => SoundParameters::PREVIEW_MOUNT,
            ],
        ]);
    }

    /**
     * Angaben für die HLS-Ausgaben. `probe_bytes` ist ein Segment jeder Qualität: So viel schreibt das Skript zur Probe,
     * bevor es die Ausgaben anlegt.
     *
     * @return array<string, mixed>
     */
    private function hls(Station $station): array
    {
        $seconds = $this->settings->int('hls.segment_seconds');
        $variants = [];
        $kbps = 0;
        foreach ($this->hlsLadder->variants() as $variant) {
            $kbps += $variant['kbps'];
            $variants[] = [
                'id' => self::identifier($station->slug().'_hls_'.$variant['variant']),
                'name' => $variant['variant'],
                'encoder' => HlsLadder::encoder($variant['kbps'], $variant['aot']),
            ];
        }

        return [
            'segment_seconds' => $seconds,
            'segments' => $this->settings->int('hls.playlist_segments'),
            'spare_segments' => $this->settings->int('hls.spare_segments'),
            'probe_bytes' => intdiv($kbps * 1000 * $seconds, 8),
            'variants' => $variants,
        ];
    }

    /** @return array<string, mixed> Angaben zur Zuspielung für `_input.liq.twig` und `_sound_gate.liq.twig` */
    private function mainInput(Station $station): array
    {
        return [
            'reserve' => false,
            'p' => '',
            'name' => 'live',
            'id' => 'quelle',
            'label' => 'quelle',
            'event' => 'source',
            'programme' => 'programm',
            'mode' => $station->sourceMode(),
            'icy' => $station->sourceProtocol() === Station::PROTOCOL_SHOUTCAST,
            'mount' => ltrim(Station::SOURCE_MOUNT, '/'),
            'pull_url' => $this->pullUrl($station->pullUrl()),
            'password' => $this->crypto->decrypt($station->sourcePasswordEncrypted()),
        ];
    }

    /** @return array<string, mixed> dieselben Angaben zur Reservequelle; ihre Namen im Skript beginnen mit „reserve“ */
    private function reserveInput(Station $station): array
    {
        $password = $station->reservePasswordEncrypted();

        return [
            'reserve' => true,
            'p' => 'reserve_',
            'name' => 'reserve',
            'id' => 'reservequelle',
            'label' => 'reserve',
            'event' => 'reserve',
            'programme' => 'reserve',
            'mode' => $station->reserveMode(),
            'icy' => false,
            'mount' => ltrim(Station::RESERVE_MOUNT, '/'),
            'pull_url' => $this->pullUrl($station->reservePullUrl()),
            'password' => $password === null ? '' : $this->crypto->decrypt($password),
        ];
    }

    /** Noch einmal direkt vor dem Verbinden: Ein Name kann seit dem Speichern ins interne Netz zeigen. */
    private function pullUrl(?string $url): ?string
    {
        return $url !== null && $this->targets->urlProblem($url) !== null ? 'http://blocked.invalid/' : $url;
    }

    public static function hash(string $script): string
    {
        return hash('sha256', $script);
    }

    /** Ein durchgereichter MP3-Strom als Datei: derselbe Encoder wie das Ersatzprogramm der Durchleitung. */
    public static function passthroughFileEncoder(int $bitrate, int $samplerate): string
    {
        return sprintf('%%ffmpeg(format="mp3", %%audio(codec="libmp3lame", b="%dk", ar=%d, ac=2))', $bitrate, $samplerate);
    }

    /** Encoder-Ausdruck von Liquidsoap für eine Stream-Vorlage. */
    public static function encoder(StreamTemplate $template): string
    {
        if ($template->codec() === 'mp3') {
            return sprintf('%%mp3(bitrate=%d, samplerate=%d, stereo=%s)', $template->bitrate(), $template->samplerate(), $template->channels() === 2 ? 'true' : 'false');
        }

        return sprintf(
            '%%fdkaac(channels=%d, samplerate=%d, bitrate=%d, aot="%s", afterburner=true, transmux="adts")',
            $template->channels(),
            $template->samplerate(),
            $template->bitrate(),
            self::FDK_AOT[$template->aacProfile() ?? 'lc'],
        );
    }

    /** Liquidsoap-Bezeichner für Ausgaben: Kleinbuchstaben, Ziffern, Unterstrich. */
    private static function identifier(string $value): string
    {
        return (string) preg_replace('~[^a-z0-9_]~', '_', strtolower($value));
    }
}
