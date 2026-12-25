<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

/**
 * Angaben zu einem Tonträger, wie GEMA und GVL sie für die Meldung brauchen, und ihre Schreibweisen. Kennungen aus der
 * Quelle, die dem Standard nicht folgen, gelten als nicht geliefert.
 */
final class RecordingFields
{
    /** Prüfbare Angaben und ihre Namen in Dateien und Meldungen; der Schlüssel steht in `usage_reports.required_fields`. */
    public const LABELS = [
        'artist' => 'Interpret',
        'title' => 'Titel',
        'album' => 'Album',
        'label' => 'Label',
        'label_code' => 'Labelcode',
        'recording_id' => 'ISRC oder Katalognummer',
        'duration' => 'Spieldauer (läuft noch)',
    ];

    /** ISO 3901: Land, Registrant, Jahr und laufende Nummer, gespeichert ohne Trennstriche. */
    public static function isrc(string $value): ?string
    {
        $value = strtoupper(str_replace(['-', ' '], '', $value));

        return preg_match('~^[A-Z]{2}[A-Z0-9]{3}\d{7}$~', $value) === 1 ? $value : null;
    }

    /** Labelcode der GVL mit vier bis sechs Ziffern, geschrieben als „LC 01234“. */
    public static function labelCode(string $value): ?string
    {
        return preg_match('~^(?:LC)?[\s-]*(\d{4,6})$~i', trim($value), $match) === 1 ? 'LC '.str_pad($match[1], 5, '0', \STR_PAD_LEFT) : null;
    }

    /**
     * Angaben aus den Zusatzfeldern der Quelle.
     *
     * @param array<mixed>                $extra   Felder der Quelle
     * @param array<string, list<string>> $sources je Angabe die Feldnamen in Kleinschreibung
     *
     * @return array<string, string>
     */
    public static function delivered(array $extra, array $sources): array
    {
        $extra = array_change_key_case($extra);
        $result = [];
        foreach ($sources as $field => $names) {
            foreach ($names as $name) {
                $value = \is_string($extra[$name] ?? null) ? trim($extra[$name]) : '';
                $value = match ($field) {
                    'isrc' => self::isrc($value),
                    'label_code' => self::labelCode($value),
                    default => $value === '' ? null : $value,
                };
                if ($value !== null) {
                    $result[$field] = $value;
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, ?string> $fields
     * @param list<string>           $required
     *
     * @return list<string> Schlüssel aus LABELS
     */
    public static function missing(array $fields, array $required): array
    {
        return array_values(array_filter($required, static fn (string $field): bool => $field === 'recording_id'
            ? ($fields['isrc'] ?? null) === null && ($fields['catalogue_number'] ?? null) === null
            : ($fields[$field] ?? null) === null));
    }

    /** @param list<string> $missing */
    public static function describe(array $missing): string
    {
        return implode(', ', array_map(static fn (string $field): string => self::LABELS[$field] ?? $field, $missing));
    }
}
