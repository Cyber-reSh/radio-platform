#!/usr/bin/env node
// Meldet sich in einem echten Browser ohne Passwort an: erst über einen einmaligen Anmeldelink, dann richtet er unter
// „Mein Konto“ einen Passkey ein und kommt damit wieder herein. Das Gerät mit Fingerabdruck ersetzt der virtuelle
// Authenticator, den Chrome über seine Fernsteuerung mitbringt; Schlüssel und Unterschriften sind echt.
//
//   node tests/e2e/passkey-check.mjs --base http://172.18.0.5:8080 --origin http://localhost:18181 --link https://…/login/link#…
//
// --base ist die Adresse von control. --origin ist die Adresse, an die control seine Passkeys bindet (PASSKEY_ORIGIN im
// Prüfstand); darunter stellt sich der Prüfer als Proxy vor die Oberfläche. Browser geben Passkeys nur über TLS oder auf
// localhost heraus, deshalb steht dort localhost mit festem Port. --link kommt aus „bin/console app:login-link <E-Mail>“;
// das Konto darf noch keinen Passkey haben.
//
// Ende 0: alles in Ordnung. Ende 1: Befund. Ende 2: Aufruf oder Prüfstand unvollständig. Ende 3: kein Browser gefunden
// oder Node zu alt.
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { ROOT, browserPath, devtools, devtoolsAddress, fail, policyForBase, shippedPolicy, sleep, startProxy } from './csp-check.mjs'

const STEP_TIMEOUT_MS = 15_000

function options(argv) {
  const out = {}
  for (let i = 0; i < argv.length; i++) {
    if (!['--base', '--origin', '--link'].includes(argv[i])) fail(2, `Unbekannte Angabe „${argv[i]}“. Erlaubt sind --base, --origin und --link.`)
    out[argv[i].slice(2)] = argv[++i]
  }
  for (const required of ['base', 'origin', 'link']) {
    if (!out[required]) fail(2, `Die Angabe --${required} fehlt. Beispiel: --base http://control:8080 --origin http://localhost:18181 --link https://app.example.org/login/link#…`)
  }
  if (!/^http:\/\/localhost:\d+$/.test(out.origin)) fail(2, `--origin muss http://localhost mit Port sein, angegeben ist „${out.origin}“.`)
  if (!/#[a-f0-9]{64}$/.test(out.link)) fail(2, 'Der Link bei --link trägt kein vollständiges Token. Erzeuge einen neuen mit „bin/console app:login-link <E-Mail>“.')
  return out
}

if (typeof WebSocket === 'undefined') fail(3, `Der Prüfer braucht Node 22 oder neuer (hier läuft ${process.version}); ihm fehlt sonst die Verbindung zur Fernsteuerung des Browsers.`)
const opt = options(process.argv.slice(2))
const binary = browserPath()
if (!binary) fail(3, 'Kein Browser gefunden. Installiere Chrome, Chromium oder Edge oder nenne den Pfad in CHROME_BIN.')

const profile = mkdtempSync(join(tmpdir(), 'passkey-check-'))
const browser = spawn(binary, ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--no-sandbox', 'about:blank'], { stdio: 'ignore' })
let proxy = null
let code = 2
try {
  const policy = policyForBase(shippedPolicy(readFileSync(join(ROOT, 'deploy', 'origin', 'compose.yaml'), 'utf8')), opt.base)
  proxy = await startProxy(opt.base.replace(/\/+$/, ''), policy, Number(new URL(opt.origin).port))
  const socket = new WebSocket(await devtoolsAddress(profile))
  await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', () => reject(new Error('Die Verbindung zur Fernsteuerung des Browsers kam nicht zustande.'))) })
  const cdp = devtools(socket)
  const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' })
  const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true })
  const page = (method, params) => cdp.send(method, params, sessionId)
  await page('Page.enable')
  await page('WebAuthn.enable')
  const { authenticatorId } = await page('WebAuthn.addVirtualAuthenticator', {
    options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
  })

  const evaluate = async (expression) => {
    const result = await page('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description ?? result.exceptionDetails.text)
    return result.result.value
  }
  /** Seite in Worten, für die Meldung, wenn ein Schritt nicht ankommt. */
  const describe = () => evaluate('location.pathname + " – " + (document.querySelector("#app")?.innerText ?? "").replace(/\\s+/g, " ").slice(0, 300)').catch((e) => e.message)
  const until = async (what, expression) => {
    for (let waited = 0; waited < STEP_TIMEOUT_MS; waited += 100) {
      if (await evaluate(expression).catch(() => false)) return console.log(`  ok ${what}`)
      await sleep(100)
    }
    throw Object.assign(new Error(`${what}: kam nicht. Zu sehen ist: ${await describe()}`), { finding: true })
  }
  const click = async (selector) => {
    await until(`„${selector}“ ist da`, `!!document.querySelector(${JSON.stringify(selector)}) && !document.querySelector(${JSON.stringify(selector)}).disabled`)
    await evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`)
  }
  // Über eine leere Seite, sonst lädt der Browser bei gleichem Pfad nur das neue Fragment.
  const open = async (path) => { await page('Page.navigate', { url: 'about:blank' }); await page('Page.navigate', { url: opt.origin + path }) }
  const at = (path) => `location.pathname === ${JSON.stringify(path)}`
  const alertSays = (text) => `(document.querySelector('[role="alert"]')?.innerText ?? '').includes(${JSON.stringify(text)})`
  const loggedIn = (yes) => `fetch('/api/me').then((r) => r.status === ${yes ? 200 : 401})`
  const linkPath = `/login/link${new URL(opt.link).hash}`

  await open(linkPath)
  await until('Anmeldelink führt ohne Passkey zu „Mein Konto“', at('/account'))
  await click('[data-testid="passkey-add"]')
  await until('Passkey steht in der Liste', `document.querySelectorAll('[data-testid="passkey-row"]').length === 1`)
  const { credentials } = await page('WebAuthn.getCredentials', { authenticatorId })
  if (credentials.length !== 1 || !credentials[0].isResidentCredential) throw Object.assign(new Error('Auf dem Gerät liegt kein auffindbarer Passkey.'), { finding: true })

  await click('.bc-logout')
  await until('abgemeldet', `${at('/login')} && ${loggedIn(false)}`)
  await click('[data-testid="passkey-login"]')
  await until('Passkey meldet an und führt zur Übersicht', `${at('/')} && ${loggedIn(true)}`)

  await click('.bc-logout')
  await until('wieder abgemeldet', `${at('/login')} && ${loggedIn(false)}`)
  await open(linkPath)
  await until('derselbe Link gilt kein zweites Mal', `${alertSays('schon benutzt')} && ${loggedIn(false)}`)

  // Gegenprobe: Ohne Fingerabdruck und ohne Passkey auf dem Gerät bleibt die Tür zu.
  await page('WebAuthn.setUserVerified', { authenticatorId, isUserVerified: false })
  await open('/login')
  await click('[data-testid="passkey-login"]')
  await until('ohne Prüfung der Person keine Anmeldung', `${alertSays('Passwort')} && ${loggedIn(false)}`)
  console.log('Anmeldelink und Passkey funktionieren im Browser.')
  code = 0
  socket.close()
} catch (error) {
  code = error.finding ? 1 : 2
  console.error(`${code === 1 ? 'FEHLER' : 'Die Prüfung der Passkeys brach ab:'} ${error.message}`)
} finally {
  proxy?.close()
  try { browser.kill() } catch { /* schon beendet */ }
  await sleep(300)
  try { rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }) } catch { /* Profilordner noch gesperrt */ }
}
process.exit(code)
