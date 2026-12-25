<?php

declare(strict_types=1);

namespace App\Shared\Application;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Übersetzt verletzte Eindeutigkeit der Datenbank in 409 mit verständlicher Meldung. Die Formulare suchen vor dem
 * Speichern selbst nach einem vorhandenen Eintrag; kommen zwei gleiche Anfragen gleichzeitig an, finden beide keinen,
 * und erst die Datenbank hält die zweite auf (Issue 196).
 */
final class UniqueConflicts
{
    private const RESUBMITTED = ' Hast du doppelt abgeschickt, ist der erste Versuch schon gespeichert; lade die Seite neu.';

    /** Name des eindeutigen Index, wie ihn PostgreSQL meldet => [Kennung, Meldung]. */
    public const MESSAGES = [
        'stations_slug_key' => ['slug_taken', 'Einen Sender mit diesem Kürzel gibt es schon. Wähle ein anderes Kürzel.'.self::RESUBMITTED],
        'stations_harbor_port_key' => ['port_taken', 'Im selben Moment wurde ein anderer Sender angelegt und hat den vorgesehenen Port bekommen. Schick das Formular noch einmal ab.'],
        'stream_templates_slug_key' => ['slug_taken', 'Ein Stream-Format mit diesem Adresskürzel gibt es schon. Wähle ein anderes Kürzel.'.self::RESUBMITTED],
        'station_streams_station_template_key' => ['stream_exists', 'Dieses Stream-Format hat der Sender schon. Lade die Seite neu, um den aktuellen Stand zu sehen.'],
        'custom_hosts_host_key' => ['host_taken', 'Diese Domain ist schon eingetragen. Eine Domain kann nur zu einem Sender gehören.'.self::RESUBMITTED],
        'host_aliases_key' => ['alias_taken', 'Diese bisherige Adresse gibt es schon. Jede Adresse kann nur zu einem Sender führen.'.self::RESUBMITTED],
        'player_widgets_station_src_key' => ['src_taken', 'Einen Player mit dieser Kennung gibt es bei diesem Sender schon. Wähle eine andere, damit die Statistik beide trennen kann.'.self::RESUBMITTED],
        'video_channels_station_key' => ['video_channel_exists', 'Den Videokanal dieses Senders hat gerade jemand anderes angelegt. Lade die Seite neu und wiederhole den Schritt.'],
        'node_groups_name_key' => ['group_exists', 'Eine Knotengruppe mit diesem Namen gibt es schon. Wähle einen anderen Namen oder ändere die vorhandene Gruppe.'.self::RESUBMITTED],
        'edge_nodes_hostname_key' => ['edge_exists', 'Für diesen Edge-Server wurden im selben Moment schon Zugangsdaten angefordert. Fordere sie noch einmal an; die neuen ersetzen die bisherigen.'],
        'users_email_key' => ['user_exists', 'Für diese E-Mail-Adresse gibt es schon ein Konto. Melde dich damit an.'],
        'passkeys_credential_key' => ['passkey_exists', 'Diesen Passkey kennt die Plattform schon. Nimm ein anderes Gerät oder melde dich mit dem vorhandenen Passkey an.'],
        'second_factors_user_key' => ['second_factor_active', 'Der zweite Faktor ist für dein Konto schon eingeschaltet. Lade die Seite neu, dann siehst du den aktuellen Stand.'],
        'memberships_user_station_key' => ['already_member', 'Diese Person gehört schon zum Team des Senders. Lade die Seite neu, um die aktuelle Liste zu sehen.'],
        'stats_report_versions_unique' => ['version_exists', 'Im selben Moment ist schon eine neue Fassung dieses Monats entstanden. Lade die Seite neu, um sie zu sehen.'],
        'report_recipients_unique' => ['recipient_exists', 'Diese Adresse wurde im selben Moment schon eingetragen. Lade die Seite neu, um die aktuelle Liste zu sehen.'],
        'track_details_station_track_key' => ['saved_meanwhile', 'Die Angaben zu diesem Titel wurden im selben Moment schon einmal gespeichert. Lade die Seite neu und prüfe sie.'],
        'uniq_12e6168521bdb235' => ['saved_meanwhile', 'Der Versand der Mediadaten wurde im selben Moment schon einmal gespeichert. Lade die Seite neu und prüfe die Angaben.'],
        'uniq_3ec1151721bdb235' => ['saved_meanwhile', 'Der Klang dieses Senders wurde im selben Moment schon einmal gespeichert. Lade die Seite neu und prüfe die Werte.'],
        'uniq_6c373ec921bdb235' => ['saved_meanwhile', 'Die Gestaltung der Mediadaten wurde im selben Moment schon einmal gespeichert. Lade die Seite neu und prüfe die Angaben.'],
    ];

    /** Null, wenn die Verletzung keinem Formular zuzuordnen ist; dann bleibt es ein unerwarteter Fehler. */
    public static function translate(UniqueConstraintViolationException $e): ?ApiException
    {
        // Der Name steht in jeder Sprache des Servers in Anführungszeichen in der ersten Zeile der Meldung.
        if (preg_match_all('/["„»«“]([a-z0-9_]+)["“”«»]/u', $e->getMessage(), $found) > 0) {
            foreach ($found[1] as $name) {
                if (isset(self::MESSAGES[$name])) {
                    return ApiException::conflict(...self::MESSAGES[$name]);
                }
            }
        }

        return null;
    }
}
