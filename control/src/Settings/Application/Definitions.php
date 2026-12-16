<?php

declare(strict_types=1);

namespace App\Settings\Application;

/**
 * Alle Laufzeit-Einstellungen mit ihren Vorgaben an einer Stelle. Der übrige Code liest nur SettingsRegistry::get().
 * Einstellungen für das Ausrollen (Adressen, Ports, Tokens) stehen in deploy/origin/.env.example.
 */
final class Definitions
{
    /** @return array<string, SettingDefinition> */
    public static function all(): array
    {
        $list = [
            new SettingDefinition('platform.name', 'Name der Plattform', SettingDefinition::TYPE_STRING, 'Radio-Plattform',
                'So heißt die Plattform in der Oberfläche, in Mails und im Titel des Browserfensters.', max: 60),
            new SettingDefinition('auth.password_min_length', 'Mindestlänge für Passwörter', SettingDefinition::TYPE_INT, 12,
                'So viele Zeichen muss ein Passwort mindestens haben.', 8, 128, 'Zeichen'),
            new SettingDefinition('auth.login_attempts', 'Anmeldeversuche', SettingDefinition::TYPE_INT, 10,
                'So viele fehlgeschlagene Anmeldungen sind je Adresse und Zeitfenster erlaubt, danach wird gesperrt.', 3, 100, 'Versuche'),
            new SettingDefinition('auth.login_window_minutes', 'Zeitfenster für Anmeldeversuche', SettingDefinition::TYPE_INT, 15,
                'In diesem Zeitraum zählen die fehlgeschlagenen Anmeldungen.', 1, 1440, 'Minuten'),
            new SettingDefinition('auth.invitation_ttl_hours', 'Gültigkeit von Einladungen', SettingDefinition::TYPE_INT, 168,
                'So lange kann eine Einladung angenommen werden.', 1, 720, 'Stunden'),
            new SettingDefinition('auth.password_reset_ttl_minutes', 'Gültigkeit von Links zum Zurücksetzen', SettingDefinition::TYPE_INT, 60,
                'So lange gilt ein Link zum Zurücksetzen des Passworts.', 10, 1440, 'Minuten'),
            new SettingDefinition('setup.exempt_paths', 'Erreichbare Pfade während der Ersteinrichtung', SettingDefinition::TYPE_LIST,
                ['/healthz', '/api/', '/status/', '/app/', '/favicon'],
                'Solange kein Administrator existiert, leitet jede andere Adresse auf die Ersteinrichtung.', 1, 50, 'Einträge',
                itemPattern: '~^/[A-Za-z0-9/_.-]*$~', itemHint: 'Jeder Eintrag beginnt mit „/“, zum Beispiel /healthz.'),
            new SettingDefinition('encoder.source_timeout_seconds', 'Wartezeit auf Daten der Quelle', SettingDefinition::TYPE_INT, 10,
                'Kommen so lange keine Daten vom Sendeprogramm, gilt die Verbindung als getrennt.', 2, 120, 'Sekunden'),
            new SettingDefinition('encoder.silence_after_seconds', 'Stille bis zur Ersatzdatei', SettingDefinition::TYPE_INT, 30,
                'Sendet die Quelle so lange nur Stille, spielt die Ersatzdatei.', 5, 600, 'Sekunden'),
            new SettingDefinition('encoder.icy_metadata_charset', 'Zeichensatz der Titel von Shoutcast-Quellen', SettingDefinition::TYPE_STRING, 'ISO-8859-1',
                'In diesem Zeichensatz schicken ältere Sendeprogramme die Titel über das Shoutcast-Protokoll.', allowed: ['ISO-8859-1', 'UTF-8', 'Windows-1252']),
            new SettingDefinition('encoder.metadata_charset', 'Zeichensatz der Titel von Icecast-Quellen', SettingDefinition::TYPE_STRING, 'UTF-8',
                'In diesem Zeichensatz schicken Sendeprogramme die Titel über das Icecast-Protokoll.', allowed: ['ISO-8859-1', 'UTF-8', 'Windows-1252']),
            new SettingDefinition('encoder.fallback_max_upload_mb', 'Größte Ersatzdatei', SettingDefinition::TYPE_INT, 50,
                'So groß darf eine hochgeladene Ersatzdatei höchstens sein.', 1, 500, 'MB'),
            new SettingDefinition('encoder.fallback_convert_timeout_seconds', 'Höchstdauer für das Umwandeln der Ersatzdatei', SettingDefinition::TYPE_INT, 120,
                'So lange darf das Umwandeln einer hochgeladenen Ersatzdatei dauern, danach bricht es mit einer Meldung ab.', 10, 900, 'Sekunden'),
            new SettingDefinition('encoder.fallback_reload_seconds', 'Abgleich der Ersatzdatei', SettingDefinition::TYPE_INT, 30,
                'In diesem Abstand sieht der Encoder nach einer neuen Ersatzdatei. Der Stream läuft dabei weiter.', 5, 3600, 'Sekunden'),
            new SettingDefinition('encoder.events_timeout_seconds', 'Wartezeit für Meldungen an die Steuerung', SettingDefinition::TYPE_INT, 5,
                'So lange wartet der Encoder auf die Steuerung, wenn er Verbindungen und Titel meldet. Der Stream wartet nie darauf.', 1, 60, 'Sekunden'),
            new SettingDefinition('live.poll_interval_seconds', 'Abfrage der Live-Daten', SettingDefinition::TYPE_INT, 10,
                'In diesem Abstand werden Hörerzahlen und Zustand der Encoder abgefragt.', 2, 300, 'Sekunden'),
            new SettingDefinition('live.stale_after_seconds', 'Live-Daten veraltet nach', SettingDefinition::TYPE_INT, 30,
                'Ist der letzte Stand der Live-Daten älter, zeigen Leitstand und Reiter Live ihn als veraltet an.', 5, 3600, 'Sekunden'),
            new SettingDefinition('status.played_history_size', 'Länge der Titelliste', SettingDefinition::TYPE_INT, 10,
                'So viele zuletzt gespielte Titel zeigt played.html.', 1, 50, 'Titel'),
            new SettingDefinition('status.max_listeners', 'Höchstzahl in 7.html', SettingDefinition::TYPE_INT, 5000,
                'Diese Zahl meldet die Statusseite 7.html als größte mögliche Hörerzahl. Manche Verzeichnisse werten sie aus.', 1, 1000000, 'Hörer'),
            new SettingDefinition('alerts.source_down_after_seconds', 'Alarm nach Ausfall', SettingDefinition::TYPE_INT, 60,
                'Bleibt die Quelle so lange getrennt, geht eine Alarm-Mail raus.', 10, 3600, 'Sekunden'),
            new SettingDefinition('alerts.repeat_interval_seconds', 'Abstand zwischen Alarmen', SettingDefinition::TYPE_INT, 900,
                'Innerhalb dieses Zeitraums geht für denselben Sender höchstens ein Alarm raus.', 60, 86400, 'Sekunden'),
            new SettingDefinition('delivery.dns_recheck_interval_seconds', 'Neue DNS-Prüfung eigener Domains', SettingDefinition::TYPE_INT, 900,
                'In diesem Abstand prüft die Plattform die DNS-Einträge eigener Domains erneut. Erst nach bestandener Prüfung bekommt eine Domain ihr Zertifikat.', 60, 86400, 'Sekunden'),
            new SettingDefinition('distribution.channels', 'Verbreitungswege', SettingDefinition::TYPE_LIST,
                ['web=Web-Player', 'app=App', 'radiode=radio.de', 'tunein=TuneIn', 'alexa=Alexa', 'other=Sonstige'],
                'Für jeden Weg bekommt jeder Stream eine eigene Adresse mit ?src=, damit die Statistik die Wege trennt.', 1, 30, 'Einträge',
                itemPattern: '~^[a-z0-9]{2,20}=.{1,40}$~u', itemHint: 'Jeder Eintrag hat die Form schlüssel=Name, zum Beispiel web=Web-Player.'),
        ];

        $byKey = [];
        foreach ($list as $definition) {
            $byKey[$definition->key] = $definition;
        }

        return $byKey;
    }
}
