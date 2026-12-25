<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use Symfony\Component\HttpFoundation\Response;

/** Dateien für Tabellenprogramme: Semikolon, UTF-8 mit Kennung, damit Excel Umlaute und Spalten von allein erkennt. */
final class Csv
{
    /**
     * @param list<string>       $head
     * @param iterable<list<string>> $rows
     */
    public static function response(array $head, iterable $rows, string $filename): Response
    {
        $lines = [self::line($head)];
        foreach ($rows as $row) {
            $lines[] = self::line($row);
        }

        return new Response("\u{FEFF}".implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param list<string> $cells */
    private static function line(array $cells): string
    {
        return implode(';', array_map(self::cell(...), $cells));
    }

    /** Ein Wert, der wie eine Formel beginnt, bekommt ein Hochkomma: Titel und Namen kommen von außen. */
    private static function cell(string $value): string
    {
        if ($value !== '' && str_contains('=+-@', $value[0]) && !is_numeric(str_replace(',', '.', $value))) {
            $value = "'".$value;
        }
        if (strpbrk($value, ";\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}
