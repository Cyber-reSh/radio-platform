# Player-Widget je Sender: Entwurf

Stand 18.12.2026. Wunsch von Mathias: ein anpassbarer Player zum Einbetten auf den Seiten der Sender und ihrer Partner
(etwa hlsports.de für Radio Lübeck), mit `src`, schwebend per JavaScript, mit Popup-Fenster und Auswertung. Er soll
technisch hochwertig sein und wertig aussehen; das Cover lässt sich abschalten; die Pegelanzeige misst den echten Ton.

## Kurz erklärt

Der Sender baut sich in der Oberfläche einen oder mehrere Player zusammen: Stil, Form, Farben, Logo, Cover an oder
aus, Pegelanzeige an oder aus. Jeder Player bekommt einen eigenen Einbettungscode mit festem `src`, damit die
Statistik jede Einbettung getrennt zählt. Eingebunden wird er mit einer Zeile `<script>`: als schwebende Leiste, als
Karte in der Seitenleiste oder als Knopf, der ein Popup-Fenster öffnet. Das Popup zeigt Cover, laufenden Titel und
Titelverlauf und ist genauso gestaltbar.

## Ziele

- Wertig: ruhige Gestaltung, große Bedienelemente, weiche Übergänge, echte Cover, präzise Typografie.
- Technisch sauber: läuft auf jeder Seite, ohne deren Design zu stören und ohne von ihm gestört zu werden.
- Anpassbar ohne Code: alles im Baukasten mit Live-Vorschau.
- Messbar: jede Einbettung zählt getrennt, mit Seite, Hördauer und Abbrüchen.

Nicht-Ziele in diesem Schritt: Pre-Roll und Werbung, Abstimmen über Titel, eigene Apps.

## Gestaltung

Grundform ist Richtung A „Glas und Cover“ aus den Mustern vom 18.12.2026. Der Sender wählt im Baukasten den Stil:

| Stil | Wirkung |
|---|---|
| Glas (Vorgabe) | Cover färbt den Hintergrund weich ein, heller Text auf getöntem Glas; ohne Cover die Senderfarbe |
| Konsole | matte Flächen, eine Signalfarbe, Pegelanzeige im Vordergrund, auf Wunsch Format und Hörerzahl |
| Senderfarbe | Farbe und Logo des Senders als Fläche, große Schrift für den Titel; Cover zuschaltbar |

Formen: **Leiste** (schwebend unten, ganze Breite oder als Kapsel in einer Ecke), **Karte** (fest in der Seite),
**Knopf** (öffnet das Popup). Einklappbar auf Cover oder Logo. Hell, dunkel oder nach dem System der Hörerin.

Einstellbar je Player: Stil, Form, Ecke und Abstand, Akzentfarbe, Hintergrund, Logo, Cover an/aus, Pegelanzeige
(aus, Pegel, Spektrum), Titelverlauf an/aus und Länge, Hörerzahl an/aus, Startlautstärke, Stream (Format) mit Ersatz,
Text des Knopfs. Schrift: eine eigene, mitgelieferte Schrift (Figtree), damit der Player überall gleich aussieht.

## Technik

- **Web Component** `<radio-player>` im Shadow DOM, ausgeliefert als eine Datei `player.js` (Ziel: unter 30 KB
  gzip, ohne Abhängigkeiten). Einbindung:
  `<script src="https://<kürzel>.out.<domain>/player.js" data-player="<id>" async></script>`.
  Ohne JavaScript bleibt ein Link auf das Popup. Wer Updates nicht automatisch will, bekommt im Baukasten den
  Code mit fester Version (`player-<version>.js`) samt `integrity` und `crossorigin="anonymous"`.
- **Ton:** `<audio>` mit dem Stream der Hörer-Adresse `<kürzel>.out.<domain>/<format>?src=<src>`. AAC zuerst, MP3
  als Ersatz, wenn der Browser AAC nicht kann oder der Stream ausfällt. Neu verbinden mit wachsendem Abstand.
  Media Session API für Sperrbildschirm, Kopfhörertasten und Cover im System.
- **Pegelanzeige:** Web Audio API (`AnalyserNode`) auf dem laufenden Ton: Pegel mit Spitzenhaltung oder Spektrum,
  synchron zum Ton, still bei Stille. Dafür senden Icecast und Verteiler CORS-Kopfzeilen. Liefert der Browser keine
  Tondaten (Safari auf iOS bei manchen Live-Streams), holt der Player die Pegel, die der Encoder ohnehin misst, live
  vom Server; die Anzeige liegt dann knapp neben dem Ton. `prefers-reduced-motion` zeigt eine ruhige Anzeige.
- **Titel und Cover:** neuer öffentlicher Endpunkt je Sender (`/now-playing.json` auf der Hörer-Adresse, mit
  Server-Sent Events für Änderungen) mit Titel, Künstler, Verlauf, Hörerzahl (wenn freigegeben) und Cover. Cover
  holt control einmal je Titel aus einer Bilddatenbank (Vorgabe: iTunes Search API, abschaltbar, Quelle als
  Einstellung) und speichert sie zwischen; ohne Treffer gilt das Logo.
- **Popup:** `https://<kürzel>.out.<domain>/player/<id>`, eigene Seite im selben Stil, spielt beim Weitersurfen
  weiter. Größe und Stil kommen aus dem Player.
- **Daten:** Tabelle `player_widgets` (Sender, Name, `src`, Einstellungen als geprüftes JSON). Die Einstellungen
  liefert `/player/<id>.json`, öffentlich und zwischengespeichert.
- **Bedienung:** Tastatur (Leertaste, Pfeile für Lautstärke), sichtbarer Fokus, Beschriftungen für Screenreader,
  Kontrast AA in jedem Stil; der Baukasten prüft eigene Farben und warnt bei zu wenig Kontrast.

## Auswertung

- Jeder Player hat ein festes `src`; die Statistik nach Verbreitungsweg zeigt ihn mit Namen.
- Neu: Aufteilung nach Seite (aus dem Referer, ohne Abfrageteil), Hördauer, Spitzen, Herkunft, Gerät und
  Abbrüche je Player, mit Zeitraumvergleich und CSV-Export.
- Der Player zählt nichts selbst und setzt keine Cookies; gezählt wird wie bisher am Zugriffsprotokoll.

## Ablauf in Teilen

1. Player-Datei, Baukasten mit Vorschau, Einbettungscode, Popup, Titel- und Cover-Endpunkt, Pegelanzeige, CORS.
2. Auswertung je Player und Seite.
3. Extras: Störungshinweis mit Ersatzstream, „Titel gerade gehört?“ mit Links zu Streamingdiensten, Teilen-Knopf.

Jeder Teil kommt als eigener Pull Request mit Tests (Vitest für die Komponente, PHP für Endpunkte und Prüfung der
Einstellungen, Gesamtlauf mit eingebettetem Player) und Bildern in allen Stilen, hell und dunkel, Handy und Desktop.

## Offen

- Bilddatenbank für Cover: iTunes Search API ist frei nutzbar, verlangt aber Nennung und hat Grenzen. Alternative
  MusicBrainz mit Cover Art Archive (langsamer, freier). Vorgabe iTunes, als Einstellung umschaltbar.
- Darf die Hörerzahl öffentlich sichtbar sein? Vorgabe: aus, je Player einschaltbar.
