<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\ScriptRenderer;
use App\Encoder\Domain\RelayOutput;
use App\Encoder\Infrastructure\LiquidsoapExtension;
use App\Sound\Domain\StationSound;
use App\Settings\Application\SettingsRegistry;
use App\Sound\Application\SoundParameters;
use App\Shared\Infrastructure\Crypto;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use App\Stations\Domain\StreamTemplate;
use App\Tests\Support\ApiTestCase;

final class ScriptRendererTest extends ApiTestCase
{
    public const FIXTURE_PASSWORD = 'fixture-source-password';
    private const FIXTURE_RELAY_PASSWORD = 'fixture-relay-password';
    private const FIXTURE_RESERVE_PASSWORD = 'fixture-reserve-password';

    public function testPushScriptUsesHarborPortAndCharsetsFromSettings(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('encoder.icy_metadata_charset', 'Windows-1252', null);
        $settings->set('encoder.source_timeout_seconds', 25, null);
        $settings->set('encoder.silence_after_seconds', 45, null);
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('port=8100,', $script);
        self::assertStringContainsString('icy_metadata_charset="CP1252"', $script);
        self::assertStringContainsString('metadata_charset="UTF-8"', $script);
        self::assertStringContainsString('timeout=25.,', $script);
        self::assertStringContainsString('max_blank=45.,', $script);
        self::assertStringContainsString('icy=false', $script);
        self::assertStringContainsString('login.user == "source"', $script);
        self::assertStringContainsString('"'.self::FIXTURE_PASSWORD.'"', $script);
        self::assertStringContainsString('environment.get("ICECAST_SOURCE_PASSWORD")', $script);
        self::assertStringNotContainsString('INTERNAL_TOKEN', $script);
    }

    /**
     * Der Encoder meldet Stille und ihr Ende an die Steuerung; daran hängen Alarm und Leitstand. Nach jedem Verbinden meldet
     * er den Zustand neu. Bis zum ersten Ton nach jedem Verbinden ist die Quelle nicht verfügbar; so bleibt das Ersatzprogramm auf Sendung.
     */
    public function testScriptReportsSilenceForPushAndPull(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('encoder.silence_after_seconds', 45, null);
        $settings->set('encoder.silence_check_seconds', 3, null);
        $settings->set('encoder.silence_threshold_db', -52, null);
        foreach ([
            $this->fixtureStation('test', 'Testsender', 8100),
            $this->fixtureStation('pull', 'Holsender', 8120, mode: Station::SOURCE_PULL, pullUrl: 'https://stream.example.org/live.mp3'),
        ] as $station) {
            $script = $this->render($station);
            self::assertStringContainsString('audible = blank.strip(id="programm", max_blank=45., threshold=current_threshold, track_sensitive=false, decoded)', $script);
            self::assertStringContainsString('program = source.available(id="programm_ab_ton", override=true, audible, on_air)', $script);
            self::assertStringContainsString("silence_threshold = -52.\n", $script);
            self::assertStringContainsString("  if not live.is_ready() then\n    awaiting_sound := true\n  end\n  audible.is_ready() and not awaiting_sound()\n", $script);
            self::assertStringContainsString('keep_event("silence_started", [("seconds", "45")])', $script);
            self::assertStringContainsString('keep_event("silence_ended", [])', $script);
            self::assertStringContainsString('thread.run(every=3., check_silence)', $script);
            self::assertSame(2, substr_count($script, "  reset_silence()\n"), 'Verbinden und Trennen setzen die Beobachtung zurück.');
            self::assertLessThan(strpos($script, 'def source_connected('), strpos($script, 'def reset_silence('));
        }
    }

    /** Die Blockgröße bestimmt die Rechenzeit der Klangkette (gemessen: 25 % eines Kerns bei 20 ms, 19 % bei 40 ms). */
    public function testFrameDurationComesFromSettings(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $script = $this->render($station);
        self::assertStringContainsString("settings.frame.duration := 0.04\n", $script);

        $this->service(SettingsRegistry::class)->set('encoder.frame_duration_ms', 80, null);
        $script = $this->render($station);
        self::assertStringContainsString("settings.frame.duration := 0.08\n", $script);
        self::assertLessThan(strpos($script, 'live = '), strpos($script, 'settings.frame.duration'), 'Die Blockgröße steht vor der ersten Quelle.');
    }

    public function testShoutcastProtocolEnablesIcy(): void
    {
        $script = $this->render($this->fixtureStation('shout', 'Shoutsender', 8110, Station::PROTOCOL_SHOUTCAST));

        self::assertStringContainsString('icy=true', $script);
        self::assertStringNotContainsString('login.user == "source"', $script);
        self::assertStringContainsString('Shoutcast v1 auf Port 8111', $script);
    }

    public function testStreamErrorRestartsTheEncoder(): void
    {
        // Nach einem abgefangenen Fehler hängt Liquidsoap den Decoder vom Takt ab; die Sendung käme nie sauber zurück.
        // Der Handler beendet den Prozess deshalb mit EX_TEMPFAIL, der encoder-agent startet ihn neu.
        $script = $this->render($this->fixtureStation('shout', 'Shoutsender', 8110, Station::PROTOCOL_SHOUTCAST));

        self::assertStringContainsString('clock.assign_new(id="shout-takt", on_error=stream_error, [live])', $script);
        // Die Meldung an die Steuerung geht vor dem Ende des Prozesses raus und wartet auf die Antwort (Issue 3).
        self::assertMatchesRegularExpression('/def stream_error\(err\) =\n  log\.severe\([^\n]+\)\n  post_event\("stream_error", \[\("kind", error\.kind\(err\)\), \("message", error\.message\(err\)\)\]\)\n  shutdown\(code=75\)\nend/', $script);
        self::assertStringContainsString("def send_event(kind, data) =\n  thread.run(fast=false, {post_event(kind, data)})\nend", $script);
        self::assertStringNotContainsString('der Takt läuft weiter', $script);
    }

    public function testPullScriptUsesInputHttp(): void
    {
        $script = $this->render($this->fixtureStation('pull', 'Holsender', 8120, mode: Station::SOURCE_PULL, pullUrl: 'https://stream.example.org/live.mp3'));

        self::assertStringContainsString('input.http(id="quelle", "https://stream.example.org/live.mp3")', $script);
        self::assertStringNotContainsString('input.harbor', $script);
    }

    /** Issue 144: Auch eine abgeholte Quelle meldet Verbinden und Trennen, sonst gilt der Sender nie als verbunden. */
    public function testPullScriptReportsConnectAndDisconnect(): void
    {
        $script = $this->render($this->fixtureStation('pull', 'Holsender', 8120, mode: Station::SOURCE_PULL, pullUrl: 'https://stream.example.org/live.mp3'));

        self::assertStringContainsString("def source_connected(headers) =\n  log.important(label=\"quelle\", \"Die abgeholte Quelle ist verbunden.\")\n  reset_silence()\n  keep_event(\"source_connected\", headers)\nend", $script);
        self::assertStringContainsString("def source_disconnected() =\n  log.important(label=\"quelle\", \"Die abgeholte Quelle ist getrennt.\")\n  reset_silence()\n  keep_event(\"source_disconnected\", [])\nend", $script);
        self::assertStringContainsString("live.on_connect(synchronous=false, source_connected)\nlive.on_disconnect(synchronous=false, source_disconnected)\n", $script);
        // Die Rückrufe hängen an der Quelle, bevor irgendetwas sie weiterverarbeitet.
        self::assertLessThan(strpos($script, 'live.on_connect('), strpos($script, 'live = input.http('));

        $push = $this->render($this->fixtureStation('test', 'Testsender', 8100));
        self::assertStringNotContainsString('live.on_connect(', $push);
        self::assertStringContainsString('on_connect=source_connected', $push);
    }

    public function testHeV2TemplateRendersFdkaacWithAot(): void
    {
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('%fdkaac(channels=2, samplerate=44100, bitrate=48, aot="mpeg4_he_aac_v2", afterburner=true, transmux="adts")', $script);
        self::assertStringContainsString('%fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts")', $script);
        self::assertStringContainsString('mount="/test/aac-low"', $script);
        self::assertStringContainsString('format="audio/aac"', $script);
    }

    public function testMp3PassthroughUsesAudioCopyAndPassthroughFallback(): void
    {
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('%ffmpeg(format="mp3", %audio.copy)', $script);
        self::assertStringContainsString('decoded = ffmpeg.decode.audio(live)', $script);
        self::assertStringContainsString('b="112k"', $script);
        self::assertMatchesRegularExpression('~mount="/test/mp3",.*?\n\s+passthrough\n\)~s', $script);
        self::assertStringContainsString('fallback_dir ^ "/" ^ station_slug', $script);
    }

    /**
     * Issue 238: playlist() lädt nach zehn erfolglosen Versuchen nie wieder neu, und ohne Ersatzprogramm gibt es den Ordner
     * noch nicht. Das Skript sieht deshalb selbst nach, im eingestellten Abstand.
     */
    public function testFallbackProgrammeIsPickedUpAtAnyTime(): void
    {
        $this->service(SettingsRegistry::class)->set('encoder.fallback_reload_seconds', 45, null);
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('fallback_file = playlist.list(', $script);
        self::assertDoesNotMatchRegularExpression('~\bplaylist\(~', (string) preg_replace('~^\s*#.*$~m', '', $script), 'playlist() gibt nach zehn Fehlversuchen auf.');
        self::assertStringContainsString('thread.run(delay=45., every=45., reload_on_change)', $script);
    }

    /**
     * Solange die Quelle läuft, holt die Durchleitung den kodierten Ersatz nicht ab. Liquidsoap 2.4.7 kodiert ihn trotzdem
     * bei jedem Takt weiter und sammelt ihn im Speicher (gemessen: nach zwei Stunden 570 MB und 92 % eines Kerns).
     */
    public function testEncodedFallbackIsDrainedWhileTheSourceRuns(): void
    {
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('fallback_encoded = ffmpeg.encode.audio(', $script);
        self::assertMatchesRegularExpression('~output\.dummy\(id="ersatz_ablauf", fallible=true, switch\(id="ersatz_ablauf_an", track_sensitive=false, \[\(\{program\.is_ready\(\)\}, fallback_encoded\)\]\)\)~', $script);

        $withoutPassthrough = $this->render($this->fixtureStation('pull', 'Holsender', 8120, mode: Station::SOURCE_PULL, pullUrl: 'https://stream.example.org/live.mp3'));
        if (!str_contains($withoutPassthrough, 'fallback_encoded')) {
            self::assertStringNotContainsString('ersatz_ablauf', $withoutPassthrough);
        }
    }

    public function testMismatchRendersMp3AsEncodedStream(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $station->recordDetectedFormat('aac 64 kbps', true);
        $script = $this->render($station);

        self::assertStringNotContainsString('%audio.copy', $script);
        self::assertStringNotContainsString('ffmpeg.decode.audio', $script);
        self::assertStringContainsString('%mp3(bitrate=128, samplerate=44100, stereo=true)', $script);
    }

    public function testDisabledStreamIsLeftOut(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $station->stream('aac-high')?->setEnabled(false);
        $script = $this->render($station);

        self::assertStringNotContainsString('/test/aac-high', $script);
        self::assertStringContainsString('/test/aac-low', $script);
    }

    public function testRelayOutputIsRendered(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $template = $this->em()->getRepository(StreamTemplate::class)->findOneBy(['slug' => 'aac-high']);
        self::assertNotNull($template);
        $crypto = $this->service(Crypto::class);
        $this->em()->persist(new RelayOutput($station, $template, 'shoutcast', 'relay.example.org', 8000, null, null, $crypto->encrypt('relay"pass#{x}')));
        $this->em()->flush();
        $script = $this->render($station);

        self::assertStringContainsString('output.shoutcast(', $script);
        self::assertStringContainsString('host="relay.example.org"', $script);
        self::assertStringContainsString('password=string.base64.decode("'.base64_encode('relay"pass#{x}').'")', $script);
        self::assertStringNotContainsString('relay"pass', $script);
    }

    public function testStationNameCannotBreakOutOfString(): void
    {
        $script = $this->render($this->fixtureStation('test', "Böser \"Name\" #{exit()}\n", 8100));

        self::assertStringNotContainsString('#{exit()}', $script);
        self::assertStringContainsString('name=string.base64.decode(', $script);
    }

    public function testScriptHashChangesWhenStationChanges(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $before = ScriptRenderer::hash($this->render($station));
        self::assertSame($before, ScriptRenderer::hash($this->render($station)));
        $station->declareSourceFormat('mp3', 192);

        self::assertNotSame($before, ScriptRenderer::hash($this->render($station)));
    }

    public function testSoundValuesNeverChangeTheScript(): void
    {
        // Klangwerte kommen über den Steuer-Socket; stünden sie im Skript, startete jede Reglerbewegung den Sender neu.
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $before = ScriptRenderer::hash($this->render($station));
        $sound = new StationSound($station, new \DateTimeImmutable('2026-12-16 12:00:00'));
        $sound->setDraft([...$sound->draft(), 'input_gain' => 6.0, 'limiter_ceiling' => -3.0], new \DateTimeImmutable('2026-12-16 12:01:00'));
        $sound->apply('Test', new \DateTimeImmutable('2026-12-16 12:02:00'));
        $this->em()->persist($sound);
        $this->em()->flush();

        self::assertSame($before, ScriptRenderer::hash($this->render($station)));
    }

    public function testSoundProcessingReplacesPassthroughAndRestartsOnlyThen(): void
    {
        $renderer = $this->service(ScriptRenderer::class);
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        self::assertTrue($renderer->soundSwitchRestarts($station));
        self::assertFalse($station->isSoundEnabled(), 'Die Prüfung lässt den Zustand des Senders unverändert.');

        $station->setSoundEnabled(true);
        $script = $this->render($station);
        self::assertStringNotContainsString('%audio.copy', $script);
        self::assertMatchesRegularExpression('~mount="/test/mp3",.*?\n\s+air\n\)~s', $script);

        $aac = $this->fixtureStation('aacsrc', 'AAC-Sender', 8130);
        $aac->declareSourceFormat('aac', 128);
        self::assertFalse($renderer->soundSwitchRestarts($aac));
    }

    public function testSoundChainUsesSettingsPreviewPortAndNoLookahead(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('sound.agc_range_db', 9, null);
        $settings->set('sound.ramp_step_ms', 40, null);
        $settings->set('sound.preview_bitrate', 160, null);
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        // ENCODER_PREVIEW_PORT_OFFSET ist im Test 20000.
        self::assertStringContainsString('port=28100,', $script);
        self::assertStringContainsString('mount="preview"', $script);
        self::assertStringContainsString('%mp3(bitrate=160)', $script);
        self::assertStringContainsString('sound_agc_gain_max = lin_of_dB(9.)', $script);
        self::assertStringContainsString('sound_agc_gain_min = lin_of_dB(-9.)', $script);
        self::assertStringContainsString('thread.run(every=0.04,', $script);
        self::assertStringContainsString('("limiter_ceiling", (-6., 0.))', $script);
        self::assertStringContainsString('sound_air_highpass_frequency = ref(40.)', $script);
        self::assertStringNotContainsString('lookahead', $script);
        // Gestapelte Hüllen aus amplify, clip, stereo.width oder normalize kosten in Liquidsoap 2.4.7 je Stufe das Doppelte.
        $sound = substr($script, (int) strpos($script, '# Klangbearbeitung.'), (int) strpos($script, '# Vorhör-Stream') - (int) strpos($script, '# Klangbearbeitung.'));
        self::assertDoesNotMatchRegularExpression('~(?<![.\w])(amplify|clip|stereo\.width|normalize|compress\.multiband)\(~', $sound);
        // stereo.width aus Liquidsoap 2.4.7 senkt schon bei Breite 0 den Pegel; die Breite ist eine eigene Mitte/Seite-Rechnung.
        self::assertStringNotContainsString('stereo.width(', $sound);
        // Jeder Schalter einer Stufe wirkt in beiden Ketten, sonst rechnet die Stufe auch ausgeschaltet weiter.
        foreach (['air', 'draft'] as $side) {
            $start = (int) strpos($script, 'sound_'.$side.'_input = ');
            $chain = substr($script, $start, (int) strpos($script, 'sound_'.$side.'_chain = ') - $start);
            foreach (SoundParameters::all() as $parameter) {
                if ($parameter->isBool() && str_ends_with($parameter->key, '_enabled')) {
                    self::assertStringContainsString('sound_'.$side.'_'.$parameter->key.'()', $chain, $parameter->key.' wirkt nicht in der Kette '.$side);
                }
            }
        }
        self::assertStringContainsString('environment.get(default="", "ENCODER_CONTROL_SOCKET")', $script);
    }

    public function testFloatFilterWritesLiquidsoapFloats(): void
    {
        self::assertSame('40.', LiquidsoapExtension::float(40));
        self::assertSame('-1.5', LiquidsoapExtension::float(-1.5));
        self::assertSame('0.7071', LiquidsoapExtension::float(0.70710678));
        self::assertSame('0.', LiquidsoapExtension::float(-0.0));
        self::assertSame('-12.', LiquidsoapExtension::float(-12.0));
    }

    /** Issue 182: Verbinden, Trennen und Stille warten auf die Steuerung; Abstand, Frist und Höchstzahl kommen aus den Einstellungen. */
    public function testKeptEventsFollowTheSettings(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('encoder.events_retry_seconds', 7, null);
        $settings->set('encoder.events_keep_hours', 2, null);
        $settings->set('encoder.events_keep_count', 40, null);
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));

        self::assertStringContainsString('thread.run(fast=false, delay=7., every=7., deliver_events)', $script);
        self::assertStringContainsString('if time() - event.at > 7200. then', $script);
        self::assertStringContainsString('if list.length(waiting_events()) >= 40 then', $script);
        self::assertSame(4, substr_count($script, '  keep_event("'), 'Verbinden, Trennen, Stille und ihr Ende warten auf die Steuerung.');
    }

    /** Issue 176: Ohne Reservequelle bleibt das Skript, wie es war; niemand bekommt wegen der neuen Funktion einen Neustart. */
    public function testScriptWithoutReserveHasNoTraceOfIt(): void
    {
        $script = $this->render($this->fixtureStation('test', 'Testsender', 8100));
        self::assertStringNotContainsStringIgnoringCase('reserve', $script);
        self::assertStringNotContainsString('on_air_now', $script);
    }

    public function testReserveTakesOverBetweenProgrammeAndFallback(): void
    {
        $script = $this->render($this->withReserve($this->fixtureStation('test', 'Testsender', 8100)));

        self::assertStringContainsString('[program, reserve_program, make_fallback("")]', $script);
        self::assertStringContainsString('  "reserve",'."\n".'  id="reservequelle",'."\n".'  port=8100,'."\n".'  auth=reserve_auth,', $script);
        self::assertStringContainsString('login.password == "'.self::FIXTURE_RESERVE_PASSWORD.'" and login.user == "source"', $script);
        self::assertStringContainsString('login.password == "'.self::FIXTURE_PASSWORD.'" and login.user == "source"', $script);
        // Eine stumme Reserve übernimmt nicht: dieselbe Prüfung wie bei der Zuspielung, mit eigenem Zustand.
        self::assertStringContainsString('reserve_audible = blank.strip(id="reserve", max_blank=30., threshold=reserve_current_threshold, track_sensitive=false, reserve)', $script);
        self::assertStringContainsString('reserve_program = source.available(id="reserve_ab_ton", override=true, reserve_audible, reserve_on_air)', $script);
        foreach (['reserve_connected', 'reserve_disconnected', 'reserve_silence_started', 'reserve_silence_ended', 'on_air'] as $event) {
            self::assertStringContainsString('keep_event("'.$event.'"', $script);
        }
        // Der durchgereichte Stream bekommt die Reserve neu kodiert, vor dem Ersatzprogramm.
        self::assertStringContainsString('[buffer(id="reserve_puffer", reserve_program), make_fallback("-durchleitung")]', $script);
        // Titel gehen nur von der Quelle raus, die gerade läuft.
        self::assertStringNotContainsString('fun (m) -> send_event("metadata", m)', $script);
    }

    public function testReserveSpeaksIcecastNextToAShoutcastSource(): void
    {
        $script = $this->render($this->withReserve($this->fixtureStation('shout', 'Shoutsender', 8110, Station::PROTOCOL_SHOUTCAST)));
        self::assertSame(1, substr_count($script, 'icy=true'));
        self::assertSame(1, substr_count($script, 'icy=false'));
    }

    public function testPullReserveIsFetchedAndGuarded(): void
    {
        $station = $this->withReserve($this->fixtureStation('test', 'Testsender', 8100), 'https://stream.example.org/reserve.mp3');
        self::assertStringContainsString('reserve = input.http(id="reservequelle", "https://stream.example.org/reserve.mp3")', $this->render($station));

        // Zeigt die Adresse inzwischen ins interne Netz, holt der Encoder sie nicht ab.
        $station->configureReserve(Station::RESERVE_PULL, 'http://127.0.0.1:8080/');
        $script = $this->render($station);
        self::assertStringNotContainsString('127.0.0.1', $script);
        self::assertStringContainsString('"http://blocked.invalid/"', $script);
    }

    /** Ein Zugang ohne Passwort nähme jedes Sendeprogramm an. */
    public function testPushReserveWithoutPasswordStaysClosed(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $station->configureReserve(Station::RESERVE_PUSH, null);
        self::assertStringNotContainsString('reserve_auth', $this->render($station));
    }

    public function testHlsBlockIsRenderedOnlyWhenEnabled(): void
    {
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $without = $this->render($station);
        self::assertStringNotContainsString('hls', $without, 'Ein Sender ohne HLS trägt keine Spur davon im Skript.');

        $station->setHlsEnabled(true);
        $script = $this->render($station);
        self::assertSame(3, substr_count($script, 'output.file.hls('), 'Je Qualität eine eigene Ausgabe.');
        foreach ([['he-aac-48', 48, 'mpeg4_he_aac'], ['aac-96', 96, 'mpeg4_aac_lc'], ['aac-192', 192, 'mpeg4_aac_lc']] as [$variant, $kbps, $aot]) {
            self::assertStringContainsString(sprintf('[("%s", %%fdkaac(channels=2, samplerate=44100, bitrate=%d, aot="%s", afterburner=true, transmux="adts"))]', $variant, $kbps, $aot), $script);
            self::assertStringContainsString(sprintf('persist_at="%s.state"', $variant), $script);
        }
        self::assertSame(3, substr_count($script, "segment_duration=4.,\n"));
        self::assertSame(3, substr_count($script, "segments=6,\n"));
        self::assertSame(3, substr_count($script, "segments_overhead=5,\n"));
        self::assertSame(3, substr_count($script, "main_playlist_writer=null,\n"), 'Die Hauptliste schreibt der Verteiler je Hörer.');
        self::assertStringContainsString('hls_root = environment.get(default="/hls", "ENCODER_HLS_DIR")', $script);
        // Eine Segmentlänge jeder Qualität: (48 + 96 + 192) kbit/s × 4 s ÷ 8.
        self::assertStringContainsString('hls_probe_bytes = 168000', $script);
        self::assertLessThan(strpos($script, 'output.file.hls('), strpos($script, 'hls_problem ='), 'Der Ordner wird geprüft, bevor eine Ausgabe entsteht.');
        self::assertStringContainsString('Der Sender läuft ohne HLS weiter.', $script);
        self::assertNotSame(ScriptRenderer::hash($without), ScriptRenderer::hash($script));
    }

    public function testLadderComesFromSetting(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $station = $this->fixtureStation('test', 'Testsender', 8100);
        $without = $this->render($station);
        $settings->set('hls.audio_ladder', ['aac:128'], null);
        $settings->set('hls.segment_seconds', 6, null);
        $settings->set('hls.playlist_segments', 10, null);
        $settings->set('hls.spare_segments', 3, null);
        self::assertSame($without, $this->render($station), 'Die Leiter ändert nur Sender mit HLS.');

        $station->setHlsEnabled(true);
        $script = $this->render($station);
        self::assertSame(1, substr_count($script, 'output.file.hls('));
        self::assertStringContainsString('[("aac-128", %fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts"))]', $script);
        self::assertStringContainsString("segment_duration=6.,\n", $script);
        self::assertStringContainsString("segments=10,\n", $script);
        self::assertStringContainsString("segments_overhead=3,\n", $script);
        self::assertStringContainsString('hls_probe_bytes = 96000', $script);
        self::assertStringNotContainsString('he-aac', $script);
    }

    public function testLadderRejectsUnknownCodecWithMessage(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        foreach (['opus:96', 'aac:63', 'aac:321', 'he-aac:23', 'he-aac:96', 'aac', 'AAC:96', 'aac:96k'] as $entry) {
            try {
                $settings->set('hls.audio_ladder', ['aac:96', $entry], null);
                self::fail(sprintf('Der Eintrag „%s“ wurde angenommen.', $entry));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertSame(sprintf('Der Eintrag „%s“ in „Qualitäten für HLS“ passt nicht. Die Leiter kennt nur he-aac mit 24 bis 64 kbit/s und aac mit 64 bis 320 kbit/s, geschrieben wie aac:96.', $entry), $error->getMessage());
            }
        }
        foreach ([[], ['aac:64', 'aac:96', 'aac:128', 'aac:160', 'aac:192', 'aac:256']] as $ladder) {
            try {
                $settings->set('hls.audio_ladder', $ladder, null);
                self::fail(sprintf('Eine Leiter mit %d Einträgen wurde angenommen.', \count($ladder)));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertSame('„Qualitäten für HLS“ braucht zwischen 1 und 5 Einträge.', $error->getMessage());
            }
        }
        $settings->set('hls.audio_ladder', ['he-aac:24', 'he-aac:64', 'aac:64', 'aac:320'], null);
        self::assertSame(['he-aac:24', 'he-aac:64', 'aac:64', 'aac:320'], $settings->list('hls.audio_ladder'));
        foreach ([['hls.segment_seconds', 1], ['hls.segment_seconds', 11], ['hls.playlist_segments', 2], ['hls.playlist_segments', 31], ['hls.spare_segments', 0], ['hls.spare_segments', 61]] as [$key, $value]) {
            try {
                $settings->set($key, $value, null);
                self::fail(sprintf('%s nahm %d an.', $key, $value));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertStringContainsString('muss zwischen', $error->getMessage());
            }
        }
    }

    public function testGoldenFixturesAreUpToDate(): void
    {
        // Der Encoder-Integrationslauf verbindet absichtlich zu Containern im eigenen Netz (Issue 60).
        $this->service(\App\Settings\Application\SettingsRegistry::class)->set('security.allowed_targets', ['icecast', 'shoutcast-missing'], null);
        // Kurze Frist, damit der Encoder-Integrationslauf auf die Meldung der Stille nicht lange wartet.
        $this->service(\App\Settings\Application\SettingsRegistry::class)->set('encoder.silence_after_seconds', 5, null);
        $dir = \dirname((string) static::getContainer()->getParameter('kernel.project_dir')).'/encoder/tests/fixtures';
        $test = $this->fixtureStation('test', 'Testsender', 8100);
        $this->addFixtureRelays($test);
        $fixtures = [
            'push-mp3' => $test,
            'shoutcast-latin1' => $this->fixtureStation('shout', 'Shoutsender', 8110, Station::PROTOCOL_SHOUTCAST),
            'pull' => $this->fixtureStation('pull', 'Holsender', 8120, mode: Station::SOURCE_PULL, pullUrl: 'http://icecast:8000/test/mp3'),
            'reserve-push' => $this->withReserve($this->fixtureStation('reserve', 'Reservesender', 8130)),
            'reserve-pull' => $this->withReserve($this->fixtureStation('spare', 'Ersatzsender', 8140), 'http://icecast:8000/test/mp3'),
            'hls' => $this->withHls($this->fixtureStation('adaptive', 'Leitersender', 8150)),
        ];
        $update = getenv('UPDATE_ENCODER_FIXTURES') === '1';
        foreach ($fixtures as $name => $station) {
            $path = $dir.'/'.$name.'.liq';
            $script = $this->render($station);
            if ($update) {
                is_dir($dir) || mkdir($dir, 0o775, true);
                file_put_contents($path, $script);
            }
            self::assertFileExists($path, 'Erzeuge die Fixtures mit UPDATE_ENCODER_FIXTURES=1 php bin/phpunit --filter testGoldenFixturesAreUpToDate.');
            self::assertSame((string) file_get_contents($path), $script, sprintf('Das Fixture %s ist veraltet. Erzeuge es mit UPDATE_ENCODER_FIXTURES=1 php bin/phpunit --filter testGoldenFixturesAreUpToDate.', $name));
        }
    }

    /**
     * Weitergaben für den Prüflauf: AAC per Icecast an den Prüf-Icecast (Mount /relay/aac-high) und die
     * durchgereichte MP3 per Shoutcast an einen Server, den es im Lauf nicht gibt. Der Lauf beweist damit,
     * dass eine ausgefallene Weitergabe die übrigen Streams nicht stört.
     */
    private function addFixtureRelays(Station $station): void
    {
        $crypto = $this->service(Crypto::class);
        $repository = $this->em()->getRepository(StreamTemplate::class);
        $aac = $repository->findOneBy(['slug' => 'aac-high']);
        $mp3 = $repository->findOneBy(['slug' => 'mp3']);
        self::assertNotNull($aac);
        self::assertNotNull($mp3);
        $this->em()->persist(new RelayOutput($station, $aac, 'icecast', 'icecast', 8000, '/relay/aac-high', 'source', $crypto->encrypt(self::FIXTURE_RELAY_PASSWORD), 'Prüf-Icecast'));
        $this->em()->persist(new RelayOutput($station, $mp3, 'shoutcast', 'shoutcast-missing', 8010, null, null, $crypto->encrypt(self::FIXTURE_RELAY_PASSWORD), 'Fehlender Shoutcast'));
        $this->em()->flush();
    }

    /** Mit `$pullUrl` holt die Plattform die Reservequelle ab, sonst bekommt sie einen eigenen Zugang. */
    private function withReserve(Station $station, ?string $pullUrl = null): Station
    {
        $station->configureReserve($pullUrl === null ? Station::RESERVE_PUSH : Station::RESERVE_PULL, $pullUrl);
        $station->setReservePasswordEncrypted($this->service(Crypto::class)->encrypt(self::FIXTURE_RESERVE_PASSWORD));
        $this->em()->flush();

        return $station;
    }

    private function withHls(Station $station): Station
    {
        $station->setHlsEnabled(true);
        $this->em()->flush();

        return $station;
    }

    private function render(Station $station): string
    {
        return $this->service(ScriptRenderer::class)->render($station);
    }

    /** Testsender mit festem Port und Passwort und einer MP3-Quelle mit 112 kbps, damit Durchleitung erkennbar ist. */
    private function fixtureStation(string $slug, string $name, int $port, string $protocol = Station::PROTOCOL_ICECAST, string $mode = Station::SOURCE_PUSH, ?string $pullUrl = null): Station
    {
        $station = new Station($slug, $name, $port, new \DateTimeImmutable('2026-12-16 12:00:00'));
        $station->setSourcePasswordEncrypted($this->service(Crypto::class)->encrypt(self::FIXTURE_PASSWORD));
        $station->configureSource($mode, $protocol, $pullUrl);
        $station->declareSourceFormat('mp3', 112);
        /** @var list<StreamTemplate> $templates */
        $templates = $this->em()->getRepository(StreamTemplate::class)->findBy(['addToNewStations' => true], ['sort' => 'ASC']);
        foreach ($templates as $template) {
            $station->addStream(new StationStream($station, $template));
        }
        $this->em()->persist($station);
        $this->em()->flush();

        return $station;
    }
}
