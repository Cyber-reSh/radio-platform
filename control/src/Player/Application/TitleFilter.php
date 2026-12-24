<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Settings\Application\SettingsRegistry;

/** Titel, die der Player nicht zeigt (Einstellung player.title_ignore_patterns), etwa Jingles und Werbung. */
final readonly class TitleFilter
{
    public function __construct(private SettingsRegistry $settings)
    {
    }

    public function hides(string $title): bool
    {
        $text = mb_strtolower($title);
        if (trim($text) === '') {
            return true;
        }
        foreach ($this->settings->list('player.title_ignore_patterns') as $pattern) {
            if ($pattern !== '' && str_contains($text, mb_strtolower((string) $pattern))) {
                return true;
            }
        }

        return false;
    }
}
