import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import AccountView from '../src/views/AccountView.vue'
import LoginLinkView from '../src/views/LoginLinkView.vue'
import LoginView from '../src/views/LoginView.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { createPasskey, deviceName, passkeysSupported, requestPasskey } from '../src/lib/passkeys'
import { details } from '../src/lib/audit'
import { errorMessage } from '../src/api'
import { session } from '../src/session'
import type { CreationOptionsJson, Me, Passkey } from '../src/types'

enableAutoUnmount(afterEach)

const ME: Me = { id: '1', name: 'Mia', email: 'mia@example.org', is_operator: true, memberships: [], second_factor: { enabled: false, recovery_codes_left: 0, setup_required: false } }
const TOKEN = 'ab'.repeat(32)
const CREATION: CreationOptionsJson = {
  rp: { id: 'app.example.org', name: 'Funkhaus' }, user: { id: 'AAEC', name: 'mia@example.org', displayName: 'Mia' }, challenge: '_-8',
  pubKeyCredParams: [{ type: 'public-key', alg: -7 }], excludeCredentials: [{ type: 'public-key', id: 'BAU' }], timeout: 90000,
}
const REQUEST = { challenge: '_-8', rpId: 'app.example.org', userVerification: 'required', timeout: 90000 }

type Reply = { status: number; body?: unknown }
let replies: Record<string, Reply | Reply[]>
let calls: { key: string; body: unknown; headers: Record<string, string> }[]
let device: { create: ReturnType<typeof vi.fn>; get: ReturnType<typeof vi.fn> }

const bytes = (...values: number[]) => new Uint8Array(values).buffer
function attestation() {
  return { id: 'BgcI', rawId: bytes(6, 7, 8), type: 'public-key', response: { clientDataJSON: bytes(255), attestationObject: bytes(1, 2), getTransports: () => ['internal'] } }
}
function assertion() {
  return { id: 'BgcI', rawId: bytes(6, 7, 8), type: 'public-key', response: { clientDataJSON: bytes(255), authenticatorData: bytes(1), signature: bytes(2), userHandle: bytes(3) } }
}
function passkey(over: Partial<Passkey> = {}): Passkey {
  return { id: 'p1', name: 'Windows-Rechner', created_at: '2026-12-24T10:00:00+00:00', last_used_at: null, ...over }
}
function domError(name: string): DOMException {
  return new DOMException('Technischer Text des Browsers', name)
}

beforeEach(() => {
  replies = {}
  calls = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const key = `${init.method} ${path}`
    calls.push({ key, body: init.body ? JSON.parse(String(init.body)) : undefined, headers: init.headers as Record<string, string> })
    const planned = replies[key]
    const reply = Array.isArray(planned) ? planned.length > 1 ? planned.shift() : planned[0] : planned
    if (!reply) return new Response(JSON.stringify({ error: { message: `Kein Muster für ${key}` } }), { status: 500, headers: { 'Content-Type': 'application/json' } })
    return new Response(reply.status === 204 ? null : JSON.stringify(reply.body), { status: reply.status, headers: { 'Content-Type': 'application/json' } })
  }))
  device = { create: vi.fn(async () => attestation()), get: vi.fn(async () => assertion()) }
  vi.stubGlobal('PublicKeyCredential', class {})
  Object.defineProperty(navigator, 'credentials', { value: device, configurable: true })
  session.loaded = true
  session.user = null
  session.meta = { spam_folder_notice: 'Spam', version: '1.2.3', platform_name: 'Funkhaus Nord', platform_host: 'stream.example.org', ingest_host: 'ingest.example.org' }
})
afterEach(() => {
  answerConfirm(false)
  vi.unstubAllGlobals()
  Reflect.deleteProperty(navigator, 'credentials')
})

async function open(path: string, component: object): Promise<{ wrapper: ReturnType<typeof mount>; router: Router }> {
  const page = { template: '<p>Seite</p>' }
  const pathname = path.replace(/[?#].*/, '')
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: pathname, component }, ...['/', '/account', '/login', '/stations', '/password/forgot'].filter((p) => p !== pathname).map((p) => ({ path: p, component: page }))],
  })
  await router.push(path)
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

describe('Passkeys im Browser', () => {
  it('übersetzt die Aufgabe des Servers für das Gerät und dessen Antwort zurück', async () => {
    const answer = await createPasskey(CREATION)
    const { publicKey } = device.create.mock.calls[0][0] as { publicKey: PublicKeyCredentialCreationOptions }
    expect([...new Uint8Array(publicKey.challenge as ArrayBuffer)]).toEqual([255, 239])
    expect([...new Uint8Array(publicKey.user.id as ArrayBuffer)]).toEqual([0, 1, 2])
    expect([...new Uint8Array(publicKey.excludeCredentials![0].id as ArrayBuffer)]).toEqual([4, 5])
    expect(publicKey.timeout).toBe(90000)
    expect(answer).toEqual({ id: 'BgcI', rawId: 'BgcI', type: 'public-key', response: { clientDataJSON: '_w', attestationObject: 'AQI', transports: ['internal'] } })

    expect(await requestPasskey(REQUEST)).toEqual({ id: 'BgcI', rawId: 'BgcI', type: 'public-key', response: { clientDataJSON: '_w', authenticatorData: 'AQ', signature: 'Ag', userHandle: 'Aw' } })
    const request = (device.get.mock.calls[0][0] as { publicKey: PublicKeyCredentialRequestOptions }).publicKey
    expect([...new Uint8Array(request.challenge as ArrayBuffer)]).toEqual([255, 239])
    expect(request.userVerification).toBe('required')
  })

  it.each([
    ['NotAllowedError', 'create', /abgebrochen.*noch einmal/],
    ['InvalidStateError', 'create', /liegt schon ein Passkey/],
    ['NotSupportedError', 'create', /anderes Gerät/],
    ['SecurityError', 'create', /https:\/\/app\.example\.org/],
    ['NotAllowedError', 'get', /abgebrochen.*Passwort/],
    ['SecurityError', 'get', /https:\/\/app\.example\.org/],
    ['UnknownError', 'get', /noch einmal/],
  ] as const)('erklärt %s bei %s', async (name, step, expected) => {
    device[step].mockRejectedValue(domError(name))
    const failure = await (step === 'create' ? createPasskey(CREATION) : requestPasskey(REQUEST)).catch((e: unknown) => e)
    expect(errorMessage(failure)).toMatch(expected)
    expect(errorMessage(failure)).not.toContain('Technischer Text')
  })

  it('schlägt einen Namen für das Gerät vor', () => {
    expect(deviceName('Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605')).toBe('iPhone')
    expect(deviceName('Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36')).toBe('Android-Gerät')
    expect(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64)')).toBe('Windows-Rechner')
    expect(deviceName('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)')).toBe('Mac')
    expect(deviceName('Mozilla/5.0 (X11; Linux x86_64)')).toBe('Linux-Rechner')
    expect(deviceName('Etwas anderes')).toBe('Passkey')
  })

  it('erkennt Browser ohne Passkeys', () => {
    expect(passkeysSupported()).toBe(true)
    vi.stubGlobal('PublicKeyCredential', undefined)
    expect(passkeysSupported()).toBe(false)
  })
})

describe('Anmelden mit Passkey', () => {
  it('meldet ohne E-Mail und Passwort an und führt zur gewünschten Seite', async () => {
    replies = { 'POST /api/login/passkey/options': { status: 200, body: REQUEST }, 'POST /api/login/passkey': { status: 200, body: ME } }
    const { wrapper, router } = await open('/login?from=/stations', LoginView)
    await wrapper.get('[data-testid="passkey-login"]').trigger('click')
    await flushPromises()
    expect(calls.map((c) => c.key)).toEqual(['POST /api/login/passkey/options', 'POST /api/login/passkey'])
    expect(calls[1].body).toMatchObject({ credential: { id: 'BgcI' } })
    expect(session.user?.name).toBe('Mia')
    expect(router.currentRoute.value.path).toBe('/stations')
  })

  it('zeigt den Grund, wenn der Passkey nicht gilt', async () => {
    replies = { 'POST /api/login/passkey/options': { status: 200, body: REQUEST }, 'POST /api/login/passkey': { status: 401, body: { error: { code: 'passkey_rejected', message: 'Dieser Passkey gehört zu keinem Konto.' } } } }
    const { wrapper, router } = await open('/login', LoginView)
    await wrapper.get('[data-testid="passkey-login"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Dieser Passkey gehört zu keinem Konto.')
    expect(router.currentRoute.value.path).toBe('/login')
  })

  it('bietet den Knopf nur an, wenn der Browser Passkeys kann', async () => {
    vi.stubGlobal('PublicKeyCredential', undefined)
    const { wrapper } = await open('/login', LoginView)
    expect(wrapper.find('[data-testid="passkey-login"]').exists()).toBe(false)
    expect(wrapper.find('#login-password').exists()).toBe(true)
  })
})

describe('Anmeldelink', () => {
  it('meldet direkt an und führt ohne Passkey zu „Mein Konto“', async () => {
    replies = { 'POST /api/login/link': { status: 200, body: ME }, 'GET /api/passkeys': { status: 200, body: { passkeys: [] } } }
    const { router } = await open(`/login/link#${TOKEN}`, LoginLinkView)
    expect(calls[0]).toMatchObject({ key: 'POST /api/login/link', headers: { 'X-Link-Token': TOKEN } })
    expect(session.user?.name).toBe('Mia')
    expect(router.currentRoute.value.fullPath).toBe('/account')
  })

  it('führt mit eingerichtetem Passkey zur Übersicht', async () => {
    replies = { 'POST /api/login/link': { status: 200, body: ME }, 'GET /api/passkeys': { status: 200, body: { passkeys: [passkey()] } } }
    expect((await open(`/login/link#${TOKEN}`, LoginLinkView)).router.currentRoute.value.path).toBe('/')
  })

  it('kommt auch ohne die Liste der Passkeys an', async () => {
    replies = { 'POST /api/login/link': { status: 200, body: ME } }
    expect((await open(`/login/link#${TOKEN}`, LoginLinkView)).router.currentRoute.value.path).toBe('/')
  })

  it('erklärt einen benutzten und einen unvollständigen Link', async () => {
    replies = { 'POST /api/login/link': { status: 410, body: { error: { code: 'login_link_used', message: 'Dieser Anmeldelink wurde schon benutzt.' } } } }
    const used = await open(`/login/link#${TOKEN}`, LoginLinkView)
    expect(used.wrapper.get('[role="alert"]').text()).toContain('schon benutzt')
    expect(used.wrapper.get('[data-testid="login-link-next"]').attributes('href')).toBe('/login')
    calls = []
    const broken = await open('/login/link#kurz', LoginLinkView)
    expect(broken.wrapper.get('[role="alert"]').text()).toContain('unvollständig')
    expect(calls).toEqual([])
  })
})

describe('Mein Konto', () => {
  beforeEach(() => { session.user = ME })

  it('richtet einen Passkey ein und zeigt ihn in der Liste', async () => {
    replies = {
      'GET /api/passkeys': [{ status: 200, body: { passkeys: [] } }, { status: 200, body: { passkeys: [passkey()] } }],
      'POST /api/passkeys/options': { status: 200, body: CREATION },
      'POST /api/passkeys': { status: 201, body: passkey() },
    }
    const { wrapper } = await open('/account', AccountView)
    expect(wrapper.text()).toContain('mia@example.org')
    expect(wrapper.get('[data-testid="passkeys-empty"]').text()).toContain('ohne Passwort')
    await wrapper.get('[data-testid="passkey-add"]').trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.key === 'POST /api/passkeys')?.body).toMatchObject({ credential: { id: 'BgcI' }, name: expect.stringMatching(/\S/) })
    expect(wrapper.findAll('[data-testid="passkey-row"]')).toHaveLength(1)
    expect(wrapper.get('[data-testid="passkey-row"]').text()).toContain('Windows-Rechner')
    expect(wrapper.get('[role="status"]').text()).toContain('Mit Passkey anmelden')
  })

  it('benennt um', async () => {
    replies = { 'GET /api/passkeys': { status: 200, body: { passkeys: [passkey()] } }, 'PATCH /api/passkeys/p1': { status: 200, body: passkey({ name: 'Büro' }) } }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('[data-testid="passkey-rename"]').trigger('click')
    const field = wrapper.get<HTMLInputElement>('#passkey-name')
    expect(field.element.value).toBe('Windows-Rechner')
    await field.setValue('Büro')
    await field.element.form!.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }))
    await flushPromises()
    expect(calls.find((c) => c.key === 'PATCH /api/passkeys/p1')?.body).toEqual({ name: 'Büro' })
    expect(wrapper.find('#passkey-name').exists()).toBe(false)
  })

  it('entfernt erst nach einer Rückfrage', async () => {
    replies = { 'GET /api/passkeys': { status: 200, body: { passkeys: [passkey()] } }, 'DELETE /api/passkeys/p1': { status: 204 } }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('[data-testid="passkey-remove"]').trigger('click')
    expect(confirmState.request?.lines.join(' ')).toContain('Windows-Rechner')
    answerConfirm(false)
    await flushPromises()
    expect(calls.some((c) => c.key.startsWith('DELETE'))).toBe(false)
    await wrapper.get('[data-testid="passkey-remove"]').trigger('click')
    answerConfirm(true)
    await flushPromises()
    expect(calls.some((c) => c.key === 'DELETE /api/passkeys/p1')).toBe(true)
  })

  it('sagt, wenn der Browser keine Passkeys kann', async () => {
    vi.stubGlobal('PublicKeyCredential', undefined)
    replies = { 'GET /api/passkeys': { status: 200, body: { passkeys: [] } } }
    const { wrapper } = await open('/account', AccountView)
    expect(wrapper.find('[data-testid="passkey-add"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Dieser Browser')
  })
})

describe('Protokoll der Anmeldungen', () => {
  it('nennt den Weg der Anmeldung', () => {
    const entry = (method: string) => ({ id: '1', actor: 'Mia', action: 'auth.login', subject_type: 'user', subject_id: null, data: { method }, created_at: '2026-12-24T10:00:00Z' })
    expect(details(entry('passkey'))).toBe('mit Passkey')
    expect(details(entry('link'))).toBe('über einen Anmeldelink')
    expect(details(entry('password'))).toBe('mit Passwort')
  })
})
