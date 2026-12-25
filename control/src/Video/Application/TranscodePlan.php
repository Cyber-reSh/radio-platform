<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Settings\Application\SettingsRegistry;
use App\Video\Domain\VideoChannel;

/**
 * Die Argumente, mit denen ffmpeg das Bild eines Kanals in seine Qualitäten kodiert und als HLS schreibt. Die Annahme
 * holt sie ab, sobald Bild ankommt, setzt Eingang und Arbeitsordner davor und startet ffmpeg. So liegen Leiter und
 * Segmente an einer Stelle, und control nennt weder Adressen noch Zugangsdaten.
 */
final readonly class TranscodePlan
{
    /** Bildhöhen der Zuspielung, für die es einen Plan gibt. */
    public const MIN_HEIGHT = 144;
    public const MAX_HEIGHT = 4320;
    /** Voreinstellungen von x264, die für Live-Bild taugen, von schnell nach gründlich. */
    public const PRESETS = ['ultrafast', 'superfast', 'veryfast', 'faster', 'fast', 'medium'];
    /** Name der Hauptliste im Ordner des Kanals und der Liste im Ordner jeder Qualität. */
    public const MASTER = 'master.m3u8';
    public const MEDIA = 'index.m3u8';

    public function __construct(private SettingsRegistry $settings, private VideoLadder $ladder)
    {
    }

    /**
     * Die Qualitäten, die sich aus dem ankommenden Bild kodieren lassen: jede der Leiter bis zu dessen Höhe. Ist das
     * Bild kleiner als jede Qualität, bleibt es in seiner Höhe mit der kleinsten Bitrate der Leiter.
     *
     * @return list<array{variant: string, height: int, kbps: int}>
     */
    public function variants(?VideoChannel $channel, int $height): array
    {
        $all = $this->ladder->variants($channel);
        $fitting = array_values(array_filter($all, static fn (array $variant): bool => $variant['height'] <= $height));
        if ($fitting !== [] || $all === []) {
            return $fitting;
        }
        $even = $height - $height % 2;

        return [['variant' => $even.'p', 'height' => $even, 'kbps' => $all[array_key_last($all)]['kbps']]];
    }

    /**
     * @return list<string> Argumente für ffmpeg nach dem Eingang, in der Reihenfolge des Aufrufs
     */
    public function arguments(?VideoChannel $channel, int $height, bool $audio): array
    {
        $variants = $this->variants($channel, $height);
        $count = \count($variants);
        $segment = $this->settings->int('hls.segment_seconds');

        $filter = sprintf('[0:v]split=%d%s', $count, implode('', array_map(static fn (int $i): string => "[s$i]", range(0, $count - 1))));
        $map = [];
        $rates = [];
        $streams = [];
        foreach ($variants as $i => $variant) {
            $filter .= sprintf(';[s%d]scale=-2:%d[v%d]', $i, $variant['height'], $i);
            array_push($map, '-map', "[v$i]");
            if ($audio) {
                array_push($map, '-map', '0:a:0');
            }
            array_push(
                $rates,
                "-b:v:$i", $variant['kbps'].'k',
                "-maxrate:v:$i", intdiv($variant['kbps'] * $this->settings->int('video.maxrate_percent'), 100).'k',
                "-bufsize:v:$i", $variant['kbps'] * $this->settings->int('video.buffer_seconds').'k',
            );
            $streams[] = ($audio ? "v:$i,a:$i" : "v:$i").',name:'.$variant['variant'];
        }

        return [
            '-filter_complex', $filter,
            ...$map,
            '-c:v', 'libx264', '-preset', $this->settings->string('video.preset'), '-pix_fmt', 'yuv420p',
            '-fpsmax', (string) $this->settings->int('video.max_fps'),
            // Jedes Segment beginnt mit einem Schlüsselbild, in jeder Qualität an derselben Stelle.
            '-force_key_frames', sprintf('expr:gte(t,n_forced*%d)', $segment), '-sc_threshold', '0',
            ...$rates,
            ...($audio ? ['-c:a', 'aac', '-b:a', $this->settings->int('video.audio_kbps').'k', '-ac', '2'] : []),
            '-f', 'hls', '-hls_time', (string) $segment,
            '-hls_list_size', (string) $this->settings->int('hls.playlist_segments'),
            '-hls_delete_threshold', (string) $this->settings->int('hls.spare_segments'),
            // append_list setzt die Liste nach einer Unterbrechung mit #EXT-X-DISCONTINUITY fort; omit_endlist hält sie offen.
            '-hls_flags', 'delete_segments+append_list+discont_start+independent_segments+omit_endlist+temp_file',
            '-hls_segment_filename', '%v/%d.ts',
            '-master_pl_name', self::MASTER,
            '-var_stream_map', implode(' ', $streams),
            // Liste und Segmente einer Qualität liegen im selben Ordner: ffmpeg nennt Segmente in der Liste ohne Ordner.
            '%v/'.self::MEDIA,
        ];
    }
}
