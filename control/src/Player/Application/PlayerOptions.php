<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Delivery\Domain\CustomHost;
use App\Player\Domain\PlayerWidget;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prüft die Optionen eines Players und ergänzt Vorgaben. Unbekannte Schlüssel lehnt sie ab, damit sich kein
 * Tippfehler still als Vorgabe durchsetzt.
 */
final readonly class PlayerOptions
{
    public const STYLES = ['glass', 'console', 'station'];
    public const FORMS = ['bar', 'capsule', 'card', 'button'];
    public const CORNERS = ['bottom-right', 'bottom-left', 'bottom-center', 'top-right', 'top-left'];
    public const THEMES = ['light', 'dark', 'auto'];
    public const METERS = ['off', 'level', 'spectrum'];
    public const FALLBACK_ACCENT = '#ff375f';
    private const HEX = '~^#[0-9a-fA-F]{6}$~';

    public function __construct(private SettingsRegistry $settings, private EntityManagerInterface $em)
    {
    }

    /** @return array<string, mixed> */
    public function defaults(Station $station): array
    {
        $branding = $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]);
        $accent = $branding instanceof StationBranding && $branding->brandColor() !== null ? mb_strtolower($branding->brandColor()) : self::FALLBACK_ACCENT;

        return [
            'style' => 'glass', 'form' => 'capsule', 'corner' => 'bottom-right', 'offset' => 16, 'theme' => 'auto',
            'accent' => $accent, 'background' => null, 'logo' => true, 'cover' => true, 'meter' => 'level',
            'history' => true, 'history_length' => min(5, $this->settings->int('player.history_max')), 'listeners' => false,
            'volume' => 80, 'stream' => null, 'fallback_stream' => null, 'button_text' => 'Live hören', 'host' => null,
        ] + PlayerWidget::ADDED_OPTIONS;
    }

    /**
     * @param array<string, mixed>      $input   geänderte Felder
     * @param array<string, mixed>|null $current gespeicherte Optionen beim Ändern
     *
     * @return array<string, mixed>
     */
    public function normalize(Station $station, array $input, ?array $current = null): array
    {
        $defaults = $this->defaults($station);
        foreach (array_keys($input) as $key) {
            if (!\array_key_exists($key, $defaults)) {
                $this->fail((string) $key, \sprintf('Die Option „%s“ kennt der Player nicht. Erlaubt sind: %s.', $key, implode(', ', array_keys($defaults))));
            }
        }
        $o = array_merge($defaults, $current ?? [], $input);

        $o['style'] = $this->choice($o, 'style', 'Stil', self::STYLES, 'glass, console oder station');
        $o['form'] = $this->choice($o, 'form', 'Form', self::FORMS, 'bar, capsule, card oder button');
        $o['corner'] = $this->choice($o, 'corner', 'Ecke', self::CORNERS, implode(', ', self::CORNERS));
        $o['theme'] = $this->choice($o, 'theme', 'Hell oder dunkel', self::THEMES, 'light, dark oder auto');
        $o['meter'] = $this->choice($o, 'meter', 'Pegelanzeige', self::METERS, 'off, level oder spectrum');
        $o['offset'] = $this->int($o, 'offset', 'Abstand zum Rand', 0, 64);
        $o['volume'] = $this->int($o, 'volume', 'Startlautstärke', 0, 100);
        $o['history_length'] = $this->int($o, 'history_length', 'Länge des Titelverlaufs', 1, $this->settings->int('player.history_max'));
        foreach (['logo' => 'Logo anzeigen', 'cover' => 'Cover anzeigen', 'history' => 'Titelverlauf anzeigen', 'listeners' => 'Hörerzahl anzeigen', 'show' => 'Sendung anzeigen', 'hls' => 'HLS zuerst'] as $key => $label) {
            if (!\is_bool($o[$key])) {
                $this->fail($key, \sprintf('„%s“ muss an oder aus sein (true oder false).', $label));
            }
        }
        $o['accent'] = $this->color($o, 'accent', 'Akzentfarbe', false);
        $o['background'] = $this->color($o, 'background', 'Hintergrund', true);
        $text = \is_string($o['button_text']) ? trim($o['button_text']) : '';
        if ($text === '' || mb_strlen($text) > 40) {
            $this->fail('button_text', 'Der Text des Knopfs braucht 1 bis 40 Zeichen, zum Beispiel „Live hören“.');
        }
        $o['button_text'] = $text;
        if ($o['stream'] === null || $o['stream'] === '') {
            $this->fail('stream', 'Bitte wähle den Stream, den der Player spielt.');
        }
        // Was schon gespeichert ist, prüft nur PlayerTargets beim Ausliefern: Ein Player bleibt bearbeitbar, auch wenn
        // seine Domain oder sein Stream inzwischen fehlt (Issue 192).
        $changed = static fn (string $key): bool => $current === null || $o[$key] !== ($current[$key] ?? null);
        $o['stream'] = $changed('stream') ? $this->stream($station, $o['stream'], 'stream') : $o['stream'];
        // HLS liefert der Sender; ein Player, der es schon gewählt hat, spielt ohne es den gewählten Stream.
        if ($o['hls'] === true && $changed('hls') && !$station->isHlsEnabled()) {
            $this->fail('hls', 'HLS ist bei diesem Sender ausgeschaltet. Schalte es unter „Allgemein“ ein, dann kann der Player damit beginnen.');
        }
        $o['fallback_stream'] = $o['fallback_stream'] === '' ? null : $o['fallback_stream'];
        if ($o['fallback_stream'] !== null && $changed('fallback_stream')) {
            $o['fallback_stream'] = $this->stream($station, $o['fallback_stream'], 'fallback_stream');
        }
        if ($o['host'] !== null && (!\is_string($o['host']) || preg_match('~^[a-z0-9.-]{1,253}$~', $o['host']) !== 1)) {
            $this->fail('host', 'Die Adresse des Players muss ein Hostname sein, etwa radio.example.org.');
        }
        if ($o['host'] !== null && $changed('host')) {
            $custom = $this->em->getRepository(CustomHost::class)->findOneBy(['station' => $station, 'host' => $o['host']]);
            if (!$custom instanceof CustomHost || !$custom->isReady()) {
                $this->fail('host', \sprintf('Die Domain %s ist bei diesem Sender noch nicht bereit. Warte, bis DNS und Zertifikat unter Adressen geprüft sind, oder nimm die Hörer-Adresse.', $o['host']));
            }
        }

        return $o;
    }

    /**
     * @param array<string, mixed> $o
     * @param list<string>         $allowed
     */
    private function choice(array $o, string $key, string $label, array $allowed, string $hint): string
    {
        if (!\is_string($o[$key]) || !\in_array($o[$key], $allowed, true)) {
            $this->fail($key, \sprintf('„%s“ muss %s sein.', $label, $hint));
        }

        return $o[$key];
    }

    /** @param array<string, mixed> $o */
    private function int(array $o, string $key, string $label, int $min, int $max): int
    {
        if (!\is_int($o[$key]) || $o[$key] < $min || $o[$key] > $max) {
            $this->fail($key, \sprintf('„%s“ muss eine ganze Zahl von %d bis %d sein.', $label, $min, $max));
        }

        return $o[$key];
    }

    /** @param array<string, mixed> $o */
    private function color(array $o, string $key, string $label, bool $nullable): ?string
    {
        if ($nullable && ($o[$key] === null || $o[$key] === '')) {
            return null;
        }
        if (!\is_string($o[$key]) || preg_match(self::HEX, $o[$key]) !== 1) {
            $this->fail($key, \sprintf('„%s“ muss eine Farbe als Hexwert sein, zum Beispiel #1f9fd6.', $label));
        }

        return mb_strtolower($o[$key]);
    }

    private function stream(Station $station, mixed $slug, string $key): string
    {
        $slug = \is_string($slug) ? $slug : '';
        if ($station->stream($slug) === null) {
            $this->fail($key, \sprintf('Den Stream „%s“ gibt es bei diesem Sender nicht. Wähle einen Stream aus der Liste.', $slug));
        }

        return $slug;
    }

    private function fail(string $key, string $message): never
    {
        throw ApiException::invalid($message, [$key => $message]);
    }
}
