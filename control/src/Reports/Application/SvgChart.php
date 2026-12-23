<?php

declare(strict_types=1);

namespace App\Reports\Application;

/**
 * Einfache Diagramme als SVG für den Bericht und das PDF: Verlauf, Balken und Wochenraster. Jedes Diagramm trägt
 * Titel und Beschreibung für Bildschirmleser; die Werte stehen zusätzlich als Tabelle im Bericht.
 */
final class SvgChart
{
    private const INK = '#111111';
    private const MUTED = '#5f5f5f';
    private const GRID = '#d8d5cc';
    private const FONT = 'DejaVu Sans, sans-serif';

    /**
     * @param list<float|int|null> $values null lässt eine Lücke, etwa vor Beginn der Erfassung
     * @param list<string>         $labels eine Beschriftung je Wert; gezeigt wird jede siebte
     */
    public static function line(array $values, array $labels, string $color, string $title, string $description, int $width = 680, int $height = 200): string
    {
        $left = 44;
        $bottom = 24;
        $top = 10;
        $plotW = $width - $left - 10;
        $plotH = $height - $bottom - $top;
        $max = max(1, ...array_map('floatval', $values ?: [0]));
        $count = max(1, \count($values) - 1);
        $parts = [];
        $part = 0;
        foreach ($values as $i => $value) {
            if ($value === null) {
                ++$part;
                continue;
            }
            $parts[$part][] = [$left + $plotW * $i / $count, $top + $plotH * (1 - (float) $value / $max)];
        }
        $svg = self::open($width, $height, $title, $description);
        foreach ([0, 0.5, 1] as $step) {
            $y = $top + $plotH * (1 - $step);
            $svg .= \sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="%s" stroke-width="1"/>', $left, $y, $width - 10, $y, self::GRID);
            $svg .= self::text($left - 6, $y + 4, self::number($max * $step), 'end');
        }
        foreach ($parts as $points) {
            if (\count($points) === 1) {
                $svg .= \sprintf('<circle cx="%.1f" cy="%.1f" r="3" fill="%s"/>', $points[0][0], $points[0][1], $color);
                continue;
            }
            $line = implode(' ', array_map(static fn (array $p): string => \sprintf('%.1f,%.1f', $p[0], $p[1]), $points));
            $area = \sprintf('%.1f,%d %s %.1f,%d', $points[0][0], $top + $plotH, $line, $points[\count($points) - 1][0], $top + $plotH);
            $svg .= \sprintf('<polygon points="%s" fill="%s" fill-opacity="0.15"/>', $area, $color);
            $svg .= \sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="2"/>', $line, $color);
        }
        foreach ($labels as $i => $label) {
            if ($i % 7 === 0) {
                $svg .= self::text($left + $plotW * $i / $count, $height - 6, $label, 'middle');
            }
        }

        return $svg.'</svg>';
    }

    /** @param list<array{label: string, value: float|int, display: string}> $bars */
    public static function bars(array $bars, string $color, string $title, string $description, int $width = 680): string
    {
        $row = 22;
        $labelW = 200;
        $valueW = 80;
        $height = max(1, \count($bars)) * $row + 4;
        $max = max(1, ...array_map(static fn (array $b): float => (float) $b['value'], $bars ?: [['value' => 0]]));
        $svg = self::open($width, $height, $title, $description);
        foreach ($bars as $i => $bar) {
            $y = 2 + $i * $row;
            $barW = ($width - $labelW - $valueW) * (float) $bar['value'] / $max;
            $svg .= self::text($labelW - 8, $y + 15, self::shorten($bar['label'], 28), 'end', self::INK);
            $svg .= \sprintf('<rect x="%d" y="%d" width="%.1f" height="%d" fill="%s"/>', $labelW, $y + 3, max(1.0, $barW), $row - 8, $color);
            $svg .= self::text($labelW + $barW + 6, $y + 15, $bar['display'], 'start', self::INK);
        }

        return $svg.'</svg>';
    }

    /**
     * Wochenraster: 7 Zeilen (Montag bis Sonntag), 24 Spalten (Stunden), Deckkraft nach Wert. Stunden ohne Wert bekommen
     * nur einen Rahmen.
     *
     * @param array<int, array<int, float>> $values [Wochentag 1–7][Stunde 0–23]
     */
    public static function grid(array $values, string $color, string $title, string $description, int $width = 680): string
    {
        $days = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
        $left = 30;
        $top = 4;
        $cellW = ($width - $left - 4) / 24;
        $cellH = 18;
        $height = $top + 7 * $cellH + 20;
        $max = 0.0;
        foreach ($values as $hours) {
            foreach ($hours as $value) {
                $max = max($max, $value);
            }
        }
        $svg = self::open($width, $height, $title, $description);
        foreach ($days as $day => $label) {
            $y = $top + ($day - 1) * $cellH;
            $svg .= self::text($left - 6, $y + 13, $label, 'end');
            for ($hour = 0; $hour < 24; ++$hour) {
                $value = $values[$day][$hour] ?? null;
                if ($value === null) {
                    $svg .= \sprintf('<rect x="%.1f" y="%.1f" width="%.1f" height="%d" fill="none" stroke="%s"/>', $left + $hour * $cellW + 0.5, $y + 0.5, $cellW - 2, $cellH - 2, self::GRID);
                    continue;
                }
                $opacity = $max > 0 ? 0.08 + 0.92 * $value / $max : 0.08;
                $svg .= \sprintf('<rect x="%.1f" y="%d" width="%.1f" height="%d" fill="%s" fill-opacity="%.2f"/>', $left + $hour * $cellW, $y, $cellW - 1, $cellH - 1, $color, $opacity);
            }
        }
        foreach ([0, 6, 12, 18] as $hour) {
            $svg .= self::text($left + $hour * $cellW, $height - 4, \sprintf('%02d:00', $hour), 'start');
        }

        return $svg.'</svg>';
    }

    /** SVG als data-URI für <img> im PDF. */
    public static function dataUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    private static function open(int $width, int $height, string $title, string $description): string
    {
        return \sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img"><title>%s</title><desc>%s</desc>',
            $width, $height, $width, $height, self::escape($title), self::escape($description),
        );
    }

    private static function text(float $x, float $y, string $text, string $anchor, string $color = self::MUTED): string
    {
        return \sprintf('<text x="%.1f" y="%.1f" font-family="%s" font-size="11" fill="%s" text-anchor="%s">%s</text>', $x, $y, self::FONT, $color, $anchor, self::escape($text));
    }

    private static function number(float $value): string
    {
        return number_format($value, $value < 10 && $value > 0 ? 1 : 0, ',', '.');
    }

    private static function shorten(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
    }
}
