// Prüft die Größe der gebauten Player-Dateien. Fremde Seiten laden player.js mit; sie darf sie nicht spürbar bremsen.
// Das Stück mit hls.js laden nur Browser ohne eigenes HLS, bei Playern mit „HLS zuerst“ und auf der Seite mit dem Bild.
import { readFileSync } from 'node:fs'
import { gzipSync } from 'node:zlib'

const files = [
  { name: 'player.js', label: 'Player-Datei', setting: 'PLAYER_MAX_GZIP_BYTES', fallback: 30720, hint: 'Entferne Ballast aus src/player/.' },
  { name: 'player-video.js', label: 'Skript der Seite mit dem Bild', setting: 'PLAYER_VIDEO_MAX_GZIP_BYTES', fallback: 10240, hint: 'Die Seite braucht nur den Ablauf aus src/player/video-page.ts; hls.js kommt als eigenes Stück.' },
  { name: 'player-hls.js', label: 'Stück für HLS', setting: 'PLAYER_HLS_MAX_GZIP_BYTES', fallback: 153600, hint: 'Prüfe, ob src/player/hls-library.ts weiter den leichten Bau von hls.js lädt.' },
]
const kb = (n) => (n / 1024).toFixed(1).replace('.', ',')
let failed = false
for (const { name, label, setting, fallback, hint } of files) {
  const raw = process.env[setting]
  const limit = raw === undefined || raw === '' ? fallback : Number(raw)
  if (!Number.isInteger(limit) || limit < 1) {
    console.error(`${setting} muss eine ganze Zahl ab 1 sein (Bytes, gepackt), ist aber „${raw}“. Korrigiere den Wert oder lass ihn weg; dann gilt ${fallback}.`)
    failed = true
    continue
  }
  let bytes
  try {
    bytes = gzipSync(readFileSync(new URL(`../../public/player/${name}`, import.meta.url))).length
  } catch {
    console.error(`${label}: Die Datei ${name} fehlt. Baue sie zuerst mit „npm run build:player“.`)
    failed = true
    continue
  }
  if (bytes > limit) {
    console.error(`${label}: gepackt ${kb(bytes)} KB groß, erlaubt sind ${kb(limit)} KB (${setting}). ${hint}`)
    failed = true
    continue
  }
  console.log(`${label}: ${kb(bytes)} KB gepackt, Grenze ${kb(limit)} KB.`)
}
process.exit(failed ? 1 : 0)
