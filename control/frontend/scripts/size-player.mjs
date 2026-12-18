// Prüft die Größe der gebauten Player-Datei. Fremde Seiten laden sie mit; sie darf sie nicht spürbar bremsen.
import { readFileSync } from 'node:fs'
import { gzipSync } from 'node:zlib'

const file = new URL('../../public/player/player.js', import.meta.url)
const limit = Number(process.env.PLAYER_MAX_GZIP_BYTES ?? 30720)
let bytes
try {
  bytes = gzipSync(readFileSync(file)).length
} catch {
  console.error('Die Player-Datei fehlt. Baue sie zuerst mit „npm run build“.')
  process.exit(1)
}
const kb = (n) => (n / 1024).toFixed(1).replace('.', ',')
if (bytes > limit) {
  console.error(`Die Player-Datei ist gepackt ${kb(bytes)} KB groß, erlaubt sind ${kb(limit)} KB (PLAYER_MAX_GZIP_BYTES). Entferne Ballast aus src/player/.`)
  process.exit(1)
}
console.log(`Player-Datei: ${kb(bytes)} KB gepackt, Grenze ${kb(limit)} KB.`)
