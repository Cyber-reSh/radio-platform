// Wertet `npm audit --omit=dev --json` aus: Funde ab der Schwelle blockieren, ein nicht erreichbares Verzeichnis warnt
// nur, ein fehlendes Lockfile blockiert. Der Rückgabewert von npm audit allein unterscheidet diese Fälle nicht.
import { execSync } from 'node:child_process'
import { pathToFileURL } from 'node:url'

const LEVELS = ['info', 'low', 'moderate', 'high', 'critical']

/**
 * @param {unknown} report Ausgabe von `npm audit --json`
 * @param {string} level kleinste Stufe, die blockiert
 * @returns {{ ok: boolean, warning?: string, message: string }}
 */
export function evaluate(report, level = 'high') {
  if (!LEVELS.includes(level)) {
    return { ok: false, message: `Die Schwelle „${level}“ kennt npm nicht. Erlaubt sind: ${LEVELS.join(', ')}.` }
  }
  if (report && typeof report === 'object' && 'error' in report) {
    const code = String(report.error?.code ?? '')
    if (code === 'ENOLOCK') return { ok: false, message: 'npm audit findet kein package-lock.json. Ohne Lockfile gibt es nichts zu prüfen; lege es mit „npm install“ an.' }
    return { ok: true, warning: `npm audit konnte das Verzeichnis der Sicherheitshinweise nicht abfragen (${code || report.error?.summary || 'Fehler'}); die Prüfung fiel für diesen Lauf aus.`, message: '' }
  }
  if (report && typeof report === 'object' && 'message' in report && !('metadata' in report)) {
    return { ok: true, warning: `npm audit konnte das Verzeichnis der Sicherheitshinweise nicht abfragen (${String(report.message)}); die Prüfung fiel für diesen Lauf aus.`, message: '' }
  }
  const counts = report?.metadata?.vulnerabilities
  if (!counts || typeof counts !== 'object') {
    return { ok: false, message: 'npm audit lieferte keine auswertbare Ausgabe. Lass „npm audit --omit=dev“ von Hand laufen und prüfe die Meldung.' }
  }
  const blocking = LEVELS.slice(LEVELS.indexOf(level)).reduce((sum, name) => sum + Number(counts[name] ?? 0), 0)
  if (blocking > 0) {
    const names = Object.keys(report.vulnerabilities ?? {}).join(', ')
    return { ok: false, message: `npm audit meldet ${blocking} Sicherheitshinweis(e) ab Stufe ${level} in den ausgelieferten Paketen: ${names}. Hebe sie mit „npm audit fix“ oder „npm update <paket>“ an.` }
  }
  return { ok: true, message: `npm audit: keine Sicherheitshinweise ab Stufe ${level} in den ausgelieferten Paketen.` }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  let text
  try {
    text = execSync('npm audit --omit=dev --json', { encoding: 'utf-8', stdio: ['ignore', 'pipe', 'ignore'] })
  } catch (error) {
    text = String(error.stdout ?? '')
  }
  let report = null
  try {
    report = JSON.parse(text)
  } catch {
    report = null
  }
  const result = evaluate(report, process.env.AUDIT_LEVEL ?? 'high')
  if (result.warning) console.log(`::warning::${result.warning}`)
  if (!result.ok) {
    console.log(`::error::${result.message}`)
    process.exit(1)
  }
  if (result.message) console.log(result.message)
}
