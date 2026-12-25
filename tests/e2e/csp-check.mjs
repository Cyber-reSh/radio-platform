#!/usr/bin/env node
// Lädt die Oberfläche in einem echten Browser und meldet jeden Verstoß gegen die Content-Security-Policy.
// Geprüft wird die Richtlinie, die deploy/origin/compose.yaml als Vorgabe ausliefert (TRAEFIK_CSP). Der Prüfer stellt
// sich dafür als kleiner Proxy vor die Oberfläche und setzt die Richtlinie als Kopfzeile auf jede HTML-Seite, so wie es
// im Betrieb Traefik tut. Der Browser öffnet die Oberfläche über diesen Proxy unter http://localhost:<Port>.
//
//   E2E_PASSWORD=… node tests/e2e/csp-check.mjs --base http://172.18.0.5:8080 --email betrieb@example.org --station e2e \
//       [--map "MAP *.radio.test 172.18.0.9"] [--period 2026-12] [--policy "default-src 'none'"] [--routes /login,/]
//       [--own-policy-pages http://e2e.out.radio.test/player/<Kennung>] [--expect-violations]
//
// --base ist die Adresse von control, wie sie der Rechner des Prüfers erreicht. --map gibt dem Browser Namen des
// Prüfstands mit, die es im DNS nicht gibt (Schreibweise von Chromes --host-resolver-rules). --own-policy-pages nennt
// Seiten (mit Komma getrennt), die ihre Richtlinie selbst mitbringen, etwa das Popup des Players auf der Hörer-Adresse:
// Der Browser öffnet sie unter ihrer eigenen Adresse; ohne Richtlinie in der Antwort gilt die Seite als Befund.
//
// Braucht Node 22 oder neuer und Chrome, Chromium oder Edge (CHROME_BIN nennt den Pfad, sonst wird gesucht).
// Ende 0: keine Verstöße (mit --expect-violations: Verstöße gefunden). Ende 1: Befund. Ende 2: Aufruf oder Prüfstand
// unvollständig. Ende 3: kein Browser gefunden oder Node zu alt.
import { spawn, spawnSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs'
import http from 'node:http'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

export const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const STATION_TABS = ['', 'stats', 'programme', 'reports', 'source', 'streams', 'sound', 'addresses', 'players', 'team', 'general']
const PUBLIC_ROUTES = ['/login', '/login/link', '/password/forgot', '/password/reset', '/invite', '/shared', '/report-mail']

export function fail(code, message) {
  console.error(message)
  process.exit(code)
}

function options(argv) {
  const out = { expectViolations: false }
  for (let i = 0; i < argv.length; i++) {
    const name = argv[i]
    if (name === '--expect-violations') out.expectViolations = true
    else if (['--base', '--email', '--station', '--map', '--period', '--policy', '--routes', '--own-policy-pages'].includes(name)) out[name.slice(2)] = argv[++i]
    else fail(2, `Unbekannte Angabe „${name}“. Erlaubt sind --base, --email, --station, --map, --period, --policy, --routes, --own-policy-pages und --expect-violations.`)
  }
  for (const required of ['base', 'email', 'station']) {
    if (!out[required]) fail(2, `Die Angabe --${required} fehlt. Beispiel: --base http://control:8080 --email betrieb@example.org --station e2e`)
  }
  if (!process.env.E2E_PASSWORD) fail(2, 'Das Passwort des Prüfkontos fehlt. Setze es in der Umgebungsvariable E2E_PASSWORD.')
  out.base = out.base.replace(/\/+$/, '')
  return out
}

/** Vorgabe der Richtlinie aus der Compose-Datei, damit der Prüfer und die Auslieferung dieselbe Zeile lesen. */
export function shippedPolicy(composeText) {
  const match = composeText.match(/TRAEFIK_CSP:\s*"\$\{TRAEFIK_CSP:-([^}]+)\}"/)
  if (!match) throw new Error('In deploy/origin/compose.yaml steht keine Vorgabe für TRAEFIK_CSP. Der Prüfer liest sie aus der Zeile „TRAEFIK_CSP: "${TRAEFIK_CSP:-…}"“.')
  return match[1].trim()
}

/** Der Prüfstand läuft ohne TLS. Wo die Richtlinie fremde Adressen über „https:“ erlaubt, gilt dort auch „http:“. */
export function policyForBase(policy, base) {
  return base.startsWith('http://') ? policy.replace(/(^|\s)https:(?=\s|;|$)/g, '$1https: http:') : policy
}

export function browserPath() {
  const candidates = [
    process.env.CHROME_BIN,
    'google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  ].filter(Boolean)
  for (const candidate of candidates) {
    if (candidate.includes('/') || candidate.includes('\\')) {
      if (existsSync(candidate)) return candidate
    } else if (spawnSync(candidate, ['--version'], { stdio: 'ignore' }).status === 0) {
      return candidate
    }
  }
  return null
}

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/**
 * Proxy vor der Oberfläche: reicht jede Anfrage an control weiter und setzt auf HTML-Seiten die Richtlinie. Der Browser
 * sieht so echte Antworten von der eigenen Adresse; die Namen der Kopfzeile Host gehen unverändert an control, damit
 * dessen Prüfung der Herkunft (Origin gegen Host) wie im Betrieb greift. Ohne `port` nimmt der Proxy einen freien.
 */
export function startProxy(upstream, policy, port = 0) {
  const target = new URL(upstream)
  const server = http.createServer((request, response) => {
    const forward = http.request({ host: target.hostname, port: target.port || 80, method: request.method, path: request.url, headers: request.headers }, (answer) => {
      const headers = { ...answer.headers }
      if (String(headers['content-type'] ?? '').includes('text/html')) {
        delete headers['content-security-policy-report-only']
        headers['content-security-policy'] = policy
      }
      response.writeHead(answer.statusCode ?? 502, headers)
      answer.pipe(response)
    })
    forward.on('error', (error) => {
      response.writeHead(502, { 'content-type': 'text/plain; charset=utf-8' })
      response.end(`Der Prüfer erreicht control unter ${upstream} nicht (${error.message}).`)
    })
    request.pipe(forward)
  })
  return new Promise((resolve, reject) => {
    server.on('error', reject)
    server.listen(port, '127.0.0.1', () => resolve({ origin: `http://localhost:${server.address().port}`, close: () => server.close() }))
  })
}

export async function devtoolsAddress(profile) {
  const file = join(profile, 'DevToolsActivePort')
  for (let i = 0; i < 150; i++) {
    if (existsSync(file)) {
      const [port, path] = readFileSync(file, 'utf8').trim().split('\n')
      if (port && path) return `ws://127.0.0.1:${port}${path}`
    }
    await sleep(100)
  }
  throw new Error('Der Browser hat nach 15 Sekunden keine Fernsteuerung geöffnet. Prüfe, ob er sich ohne Fenster starten lässt (--headless=new).')
}

/** Kleinster Client für das DevTools-Protokoll: Befehle mit Antwort, Ereignisse je Sitzung. */
export function devtools(socket) {
  let next = 1
  const waiting = new Map()
  const listeners = []
  socket.addEventListener('message', (event) => {
    const message = JSON.parse(event.data)
    if (message.id && waiting.has(message.id)) {
      const { resolve, reject, method } = waiting.get(message.id)
      waiting.delete(message.id)
      if (message.error) reject(new Error(`${method}: ${message.error.message}`))
      else resolve(message.result)
    } else if (message.method) {
      for (const listener of listeners) listener(message.method, message.params ?? {}, message.sessionId)
    }
  })
  return {
    send(method, params = {}, sessionId) {
      const id = next++
      socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }))
      return new Promise((resolve, reject) => waiting.set(id, { resolve, reject, method }))
    },
    on(listener) { listeners.push(listener) },
  }
}

async function main() {
  if (typeof WebSocket === 'undefined') fail(3, `Der Prüfer braucht Node 22 oder neuer (hier läuft ${process.version}); ihm fehlt sonst die Verbindung zur Fernsteuerung des Browsers.`)
  const opt = options(process.argv.slice(2))
  const shipped = opt.policy ?? shippedPolicy(readFileSync(join(ROOT, 'deploy', 'origin', 'compose.yaml'), 'utf8'))
  const policy = opt.policy ?? policyForBase(shipped, opt.base)
  const period = opt.period ?? new Date().toISOString().slice(0, 7)
  const routes = opt.routes
    ? opt.routes.split(',').map((r) => ({ path: r.trim(), login: !PUBLIC_ROUTES.includes(r.trim()) }))
    : [
        ...PUBLIC_ROUTES.map((path) => ({ path, login: false })),
        ...['/', '/stations', ...STATION_TABS.map((tab) => `/stations/${opt.station}${tab ? `/${tab}` : ''}`), '/reports',
          `/reports/${opt.station}/${period}`, '/account', '/templates', '/settings', '/audit', '/diese-seite-gibt-es-nicht'].map((path) => ({ path, login: true })),
      ]
  for (const url of (opt['own-policy-pages'] ?? '').split(',').map((u) => u.trim()).filter(Boolean)) {
    if (!/^https?:\/\//.test(url)) fail(2, `„${url}“ bei --own-policy-pages ist keine vollständige Adresse. Beispiel: http://e2e.out.radio.test/player/<Kennung>`)
    routes.push({ path: url, login: false, own: true })
  }

  const binary = browserPath()
  if (!binary) fail(3, 'Kein Browser gefunden. Installiere Chrome, Chromium oder Edge oder nenne den Pfad in CHROME_BIN.')
  const profile = mkdtempSync(join(tmpdir(), 'csp-check-'))
  const flags = ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check',
    '--disable-gpu', '--mute-audio', '--no-sandbox', ...(opt.map ? [`--host-resolver-rules=${opt.map}`] : []), 'about:blank']
  const browser = spawn(binary, flags, { stdio: 'ignore' })
  const proxy = await startProxy(opt.base, policy)
  const stop = () => { proxy.close(); try { browser.kill() } catch { /* schon beendet */ } }
  let code = 2
  try {
    const socket = new WebSocket(await devtoolsAddress(profile))
    await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', () => reject(new Error('Die Verbindung zur Fernsteuerung des Browsers kam nicht zustande.'))) })
    const cdp = devtools(socket)
    const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' })
    const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true })
    const page = (method, params) => cdp.send(method, params, sessionId)

    const violations = []
    // Fehler der Seite selbst (Skriptfehler, Meldungen des Browsers, gescheiterte Anfragen): Sie erklären, warum eine
    // Seite nicht gezeichnet wurde, und stehen dann bei der Meldung dabei.
    let pageErrors = []
    const urls = new Map()
    const pending = new Map()
    let current = '(Start)'
    let loaded = null
    // Richtlinie, die die zuletzt geöffnete Seite selbst mitgebracht hat (null: keine).
    let documentPolicy = null
    let documentStatus = 0
    const note = (directive, blocked) => {
      const entry = `${directive || 'unbekannte Regel'} → ${blocked || 'eingebetteter Inhalt'}`
      if (!violations.some((v) => v.route === current && v.entry === entry)) violations.push({ route: current, entry })
    }
    cdp.on((method, params, session) => {
      if (session !== sessionId) return
      if (method === 'Audits.issueAdded' && params.issue?.code === 'ContentSecurityPolicyIssue') {
        const d = params.issue.details?.contentSecurityPolicyIssueDetails ?? {}
        if (!d.isReportOnly) note(d.violatedDirective, d.blockedURL)
      } else if (method === 'Runtime.consoleAPICalled' && params.args?.[0]?.value === '__csp__') {
        note(params.args[1]?.value, params.args[2]?.value)
      } else if (method === 'Runtime.exceptionThrown') {
        pageErrors.push(`Skriptfehler: ${params.exceptionDetails?.exception?.description ?? params.exceptionDetails?.text ?? 'ohne Text'}`.split('\n')[0])
      } else if (method === 'Log.entryAdded' && params.entry?.level === 'error') {
        pageErrors.push(`Browser: ${params.entry.text}${params.entry.url ? ` (${params.entry.url})` : ''}`)
      } else if (method === 'Network.responseReceived' && params.type === 'Document') {
        const header = Object.entries(params.response?.headers ?? {}).find(([name]) => name.toLowerCase() === 'content-security-policy')
        documentPolicy = header ? String(header[1]) : null
        documentStatus = params.response?.status ?? 0
      } else if (method === 'Network.requestWillBeSent') {
        urls.set(params.requestId, params.request.url)
        if (!['EventSource', 'WebSocket', 'Media'].includes(params.type)) pending.set(params.requestId, true)
      } else if (method === 'Network.loadingFinished' || method === 'Network.loadingFailed') {
        if (method === 'Network.loadingFailed' && !params.canceled) pageErrors.push(`Anfrage gescheitert: ${urls.get(params.requestId) ?? '?'} (${params.blockedReason ?? params.errorText})`)
        pending.delete(params.requestId)
      } else if (method === 'Page.loadEventFired' && loaded) {
        loaded()
      }
    })
    for (const domain of ['Page', 'Runtime', 'Network', 'Audits', 'Log']) await page(`${domain}.enable`)
    await page('Page.addScriptToEvaluateOnNewDocument', {
      source: "document.addEventListener('securitypolicyviolation', (e) => console.debug('__csp__', e.effectiveDirective, e.blockedURI || e.sample || ''))",
    })

    const evaluate = async (expression) => {
      const result = await page('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
      if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description ?? result.exceptionDetails.text)
      return result.result.value
    }
    /** Öffnet die Seite neu, wartet auf das Laden und darauf, dass die Anfragen der Oberfläche zur Ruhe kommen. */
    const open = async (path) => {
      current = path
      pageErrors = []
      documentPolicy = null
      documentStatus = 0
      pending.clear()
      const done = new Promise((resolve) => { loaded = resolve })
      const { errorText } = await page('Page.navigate', { url: /^https?:\/\//.test(path) ? path : proxy.origin + path })
      if (errorText) throw new Error(`Die Seite ${path} ließ sich nicht öffnen (${errorText}). Läuft der Prüfstand unter ${opt.base}, und kennt der Browser den Namen (--map)?`)
      await Promise.race([done, sleep(20000)])
      for (let quiet = 0, waited = 0; quiet < 800 && waited < 12000; waited += 100) {
        await sleep(100)
        quiet = pending.size === 0 ? quiet + 100 : 0
      }
      // Gezeichnet heißt: Die Oberfläche hat Text in #app, eine Seite mit eigener Richtlinie hat Text oder einen Player mit Inhalt.
      return evaluate('({ path: location.pathname, title: document.title, text: (document.querySelector("#app")?.innerText ?? "").trim().length, own: (document.body?.innerText ?? "").trim().length + (document.querySelector("radio-player")?.shadowRoot?.childElementCount ?? 0) })')
    }

    let problems = 0
    let signedIn = false
    for (const route of routes) {
      if (route.login && !signedIn) {
        await open('/login')
        const status = await evaluate(`fetch('/api/login', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: ${JSON.stringify(JSON.stringify({ email: opt.email, password: process.env.E2E_PASSWORD }))} }).then((r) => r.status, (e) => 'Fehler: ' + e.message)`)
        if (status !== 200 && status !== 204) {
          // Unter einer strengen Richtlinie ist schon die Anmeldung blockiert; das zählt dort als Befund, nicht als Abbruch.
          if (opt.expectViolations) break
          throw new Error(`Die Anmeldung als ${opt.email} gelang nicht (Antwort ${status}). Prüfe Konto und E2E_PASSWORD.`)
        }
        signedIn = true
      }
      const before = violations.length
      const state = await open(route.path)
      const found = violations.length - before
      // Eine Seite zählt nur als geprüft, wenn sie wirklich gezeichnet wurde und nicht bei der Anmeldung gelandet ist.
      const rendered = route.own ? state.own > 0 : state.text > 0 && (!route.login || state.path !== '/login')
      if (route.own && documentStatus >= 400) {
        problems++
        console.log(`  FEHLER ${route.path}: Die Seite antwortet mit ${documentStatus} und wurde damit nicht geprüft. Gibt es sie im Prüfstand, und ist sie eingeschaltet?`)
      } else if (route.own && !documentPolicy) {
        problems++
        console.log(`  FEHLER ${route.path}: Die Antwort trägt keine Content-Security-Policy. Die Seite soll ihre eigene Richtlinie mitbringen.`)
      } else if (!rendered && !opt.expectViolations) {
        problems++
        console.log(`  FEHLER ${route.path}: nicht gezeichnet (gelandet auf ${state.path}, ${state.text} Zeichen Text). Die Seite wurde damit nicht geprüft.`)
        for (const line of [...new Set(pageErrors)].slice(0, 8)) console.log(`    ${line}`)
      } else {
        console.log(`  ${found ? 'VERSTOSS' : 'ohne Verstoß'} ${route.path} („${state.title}“${found ? `, ${found} Meldungen` : ''}${route.own ? `, eigene Richtlinie: ${documentPolicy}` : ''})`)
      }
    }
    for (const v of violations) console.log(`  ${v.route}: ${v.entry}`)
    if (opt.expectViolations) {
      code = violations.length > 0 ? 0 : 1
      console.log(code === 0
        ? `Gegenprobe bestanden: ${violations.length} Verstöße gegen die strenge Richtlinie gemeldet.`
        : 'Gegenprobe gescheitert: Der Prüfer meldet unter einer strengen Richtlinie keinen Verstoß, er würde also auch echte übersehen.')
    } else {
      code = violations.length === 0 && problems === 0 ? 0 : 1
      console.log(code === 0
        ? `${routes.length} Seiten ohne Verstoß gegen die Richtlinie geladen.`
        : `${violations.length} Verstöße und ${problems} nicht geprüfte Seiten. Passe die Oberfläche an oder erweitere die Richtlinie um die genannte Quelle (Oberfläche: TRAEFIK_CSP in deploy/origin/compose.yaml).`)
      console.log(`Geprüfte Richtlinie: ${policy}`)
      if (policy !== shipped) console.log('Der Prüfstand läuft ohne TLS: Wo die ausgelieferte Richtlinie fremde Quellen über „https:“ erlaubt, galt hier zusätzlich „http:“.')
    }
    socket.close()
  } catch (error) {
    console.error(`Die Prüfung der Content-Security-Policy brach ab: ${error.message}`)
    code = 2
  } finally {
    stop()
    await sleep(300)
    try { rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }) } catch { /* Profilordner noch gesperrt */ }
  }
  process.exit(code)
}

// Als Programm gestartet läuft die Prüfung; als Modul geladen stehen nur die Hilfen bereit (Richtlinie, Browser, Proxy; siehe passkey-check.mjs).
if (process.argv[1]?.replace(/\\/g, '/').endsWith('/csp-check.mjs')) {
  await main()
}
