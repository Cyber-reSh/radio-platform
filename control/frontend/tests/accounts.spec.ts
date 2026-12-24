import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import AccountsView from '../src/views/AccountsView.vue'
import AccountView from '../src/views/AccountView.vue'
import LoginView from '../src/views/LoginView.vue'
import QrCode from '../src/components/QrCode.vue'
import { api } from '../src/api'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { details } from '../src/lib/audit'
import { router as appRouter } from '../src/router'
import { session } from '../src/session'
import type { AccountRow, Me } from '../src/types'

enableAutoUnmount(afterEach)

const OFF = { enabled: false, recovery_codes_left: 0, setup_required: false }
const ON = { enabled: true, recovery_codes_left: 9, setup_required: false }
const SECRET = 'JBSWY3DPEHPK3PXP'
const URI = `otpauth://totp/Funkhaus:mia%40example.org?secret=${SECRET}&issuer=Funkhaus`
const CODES = ['abcd-efgh-jkmn-pqrs', 'tuvw-xyz2-3456-789a']

type Reply = { status: number; body?: unknown }
let replies: Record<string, Reply | Reply[]>
let calls: { key: string; body: unknown }[]

function me(over: Partial<Me> = {}): Me {
  return { id: '1', name: 'Mia', email: 'mia@example.org', is_operator: true, memberships: [], second_factor: OFF, ...over }
}
function account(over: Partial<AccountRow> = {}): AccountRow {
  return {
    id: 'a1', name: 'Anna Team', email: 'anna@example.org', is_operator: false, is_self: false,
    memberships: [{ station: 'visador', station_name: 'Visador Radio', role: 'station_admin' }],
    created_at: '2026-12-01T10:00:00+00:00', last_login_at: null, locked_at: null, second_factor: true, passkeys: 0, ...over,
  }
}
const refused = (status: number, code: string, message: string, fields?: Record<string, string>): Reply => ({ status, body: { error: { code, message, fields } } })
const sent = (key: string) => calls.filter((c) => c.key === key)

beforeEach(() => {
  replies = { 'GET /api/passkeys': { status: 200, body: { passkeys: [] } } }
  calls = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const key = `${init.method} ${path}`
    calls.push({ key, body: init.body ? JSON.parse(String(init.body)) : undefined })
    const planned = replies[key]
    const reply = Array.isArray(planned) ? planned.length > 1 ? planned.shift() : planned[0] : planned
    if (!reply) return new Response(JSON.stringify({ error: { message: `Kein Muster für ${key}` } }), { status: 500, headers: { 'Content-Type': 'application/json' } })
    return new Response(reply.status === 204 ? null : JSON.stringify(reply.body), { status: reply.status, headers: { 'Content-Type': 'application/json' } })
  }))
  session.loaded = true
  session.error = null
  session.user = me()
  session.meta = { spam_folder_notice: 'Spam', version: '1.2.3', platform_name: 'Funkhaus', platform_host: 'stream.example.org', ingest_host: 'ingest.example.org' }
})
afterEach(() => {
  answerConfirm(false)
  vi.unstubAllGlobals()
})

async function open(path: string, component: object): Promise<{ wrapper: ReturnType<typeof mount>; router: Router }> {
  const page = { template: '<p>Seite</p>' }
  const pathname = path.replace(/[?#].*/, '')
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: pathname, component }, ...['/', '/account', '/login', '/stations', '/password/forgot', '/stations/:slug'].filter((p) => p !== pathname).map((p) => ({ path: p, component: page }))],
  })
  await router.push(path)
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}
type Wrapper = Awaited<ReturnType<typeof open>>['wrapper']
async function submit(wrapper: Wrapper, form: string): Promise<void> {
  await wrapper.get(form).trigger('submit')
  await flushPromises()
}

describe('Anmelden mit zweitem Faktor', () => {
  beforeEach(() => { session.user = null })

  async function passwordStep(wrapper: Wrapper): Promise<void> {
    await wrapper.get('#login-email').setValue('mia@example.org')
    await wrapper.get('#login-password').setValue('geheim')
    await submit(wrapper, 'form')
  }

  it('fragt nach dem Passwort den Code ab und schickt beides zusammen', async () => {
    replies['POST /api/login'] = [refused(401, 'second_factor_required', 'Gib jetzt den Code ein.'), { status: 200, body: me({ second_factor: ON }) }]
    const { wrapper, router } = await open('/login?from=/stations', LoginView)
    await passwordStep(wrapper)
    expect(wrapper.find('[role="alert"]').exists(), 'Der fehlende Code ist kein Fehler.').toBe(false)
    const field = wrapper.get<HTMLInputElement>('#login-code')
    expect(document.activeElement).toBe(field.element)
    expect(field.attributes('autocomplete')).toBe('one-time-code')
    await field.setValue('123 456')
    await submit(wrapper, 'form')
    expect(sent('POST /api/login').map((c) => c.body)).toEqual([
      { email: 'mia@example.org', password: 'geheim' },
      { email: 'mia@example.org', password: 'geheim', code: '123 456' },
    ])
    expect(router.currentRoute.value.path).toBe('/stations')
  })

  it('bleibt bei einem falschen Code auf dem Schritt und leert das Feld', async () => {
    replies['POST /api/login'] = [refused(401, 'second_factor_required', '…'), refused(401, 'second_factor_rejected', 'Der Code stimmt nicht.')]
    const { wrapper } = await open('/login', LoginView)
    await passwordStep(wrapper)
    await wrapper.get('#login-code').setValue('000000')
    await submit(wrapper, 'form')
    expect(wrapper.get('[role="alert"]').text()).toContain('Der Code stimmt nicht.')
    expect(wrapper.get<HTMLInputElement>('#login-code').element.value).toBe('')
  })

  it('nimmt einen Wiederherstellungscode und führt zurück zum Passwort', async () => {
    replies['POST /api/login'] = refused(401, 'second_factor_required', '…')
    const { wrapper } = await open('/login', LoginView)
    await passwordStep(wrapper)
    expect(wrapper.get('#login-code').attributes('inputmode')).toBe('numeric')
    await wrapper.get('[data-testid="use-recovery-code"]').trigger('click')
    expect(wrapper.get('#login-code').attributes('inputmode')).toBe('text')
    expect(wrapper.get('label[for="login-code"]').text()).toBe('Wiederherstellungscode')
    await wrapper.get('[data-testid="login-back"]').trigger('click')
    expect(wrapper.find('#login-code').exists()).toBe(false)
    expect(wrapper.get<HTMLInputElement>('#login-email').element.value).toBe('mia@example.org')
  })
})

describe('Mein Konto', () => {
  it('speichert einen neuen Namen', async () => {
    replies['PATCH /api/account'] = { status: 200, body: me({ name: 'Mia Meer' }) }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('#account-name').setValue('Mia Meer')
    await submit(wrapper, '[data-testid="name-form"]')
    expect(sent('PATCH /api/account')[0].body).toEqual({ name: 'Mia Meer' })
    expect(session.user?.name).toBe('Mia Meer')
  })

  it('ändert das Passwort mit dem alten und leert danach die Felder', async () => {
    replies['POST /api/account/password'] = [
      refused(422, 'invalid_input', 'Das aktuelle Passwort stimmt nicht.', { current_password: 'Das aktuelle Passwort stimmt nicht.' }),
      { status: 200, body: { message: 'Dein Passwort ist geändert.' } },
    ]
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('#password-current').setValue('alt')
    await wrapper.get('#password-new').setValue('ein langes neues')
    await submit(wrapper, '[data-testid="password-form"]')
    expect(wrapper.get('#password-current-error').text()).toContain('stimmt nicht')
    expect(wrapper.get('#password-current').attributes('aria-invalid')).toBe('true')
    await submit(wrapper, '[data-testid="password-form"]')
    expect(sent('POST /api/account/password')[1].body).toEqual({ current_password: 'alt', password: 'ein langes neues' })
    expect(wrapper.get<HTMLInputElement>('#password-new').element.value).toBe('')
    expect(wrapper.text()).toContain('Dein Passwort ist geändert.')
  })

  it('richtet den zweiten Faktor mit QR-Code ein und zeigt die Codes ein Mal', async () => {
    replies['POST /api/account/second-factor/begin'] = { status: 200, body: { secret: SECRET, uri: URI } }
    replies['POST /api/account/second-factor'] = { status: 201, body: { recovery_codes: CODES } }
    replies['GET /api/me'] = { status: 200, body: me({ second_factor: { ...ON, recovery_codes_left: 2 } }) }
    replies['GET /api/meta'] = { status: 200, body: session.meta }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('#factor-password').setValue('geheim')
    await submit(wrapper, '[data-testid="factor-password-form"]')
    expect(sent('POST /api/account/second-factor/begin')[0].body).toEqual({ current_password: 'geheim' })
    expect(wrapper.find('[data-testid="qr-code"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('JBSW Y3DP EHPK 3PXP')
    expect(wrapper.get('[data-testid="open-app"]').attributes('href')).toBe(URI)

    await wrapper.get('#factor-code').setValue('123456')
    await submit(wrapper, '[data-testid="factor-code-form"]')
    expect(sent('POST /api/account/second-factor')[0].body).toEqual({ code: '123456' })
    expect(wrapper.findAll('[data-testid="recovery-code"]').map((c) => c.text())).toEqual(CODES)
    expect(session.user?.second_factor.enabled).toBe(true)
    await wrapper.get('[data-testid="recovery-done"]').trigger('click')
    expect(wrapper.find('[data-testid="recovery-code"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('2 Wiederherstellungscodes')
  })

  it('erneuert die Codes und schaltet aus, beides nur mit Passwort', async () => {
    session.user = me({ second_factor: ON })
    replies['POST /api/account/second-factor/recovery-codes'] = { status: 200, body: { recovery_codes: CODES } }
    replies['POST /api/account/second-factor/disable'] = { status: 200, body: { message: 'Aus.' } }
    replies['GET /api/me'] = [{ status: 200, body: me({ second_factor: ON }) }, { status: 200, body: me() }]
    replies['GET /api/meta'] = { status: 200, body: session.meta }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('[data-testid="renew-codes"]').trigger('click')
    await wrapper.get('#factor-password').setValue('geheim')
    await submit(wrapper, '[data-testid="factor-password-form"]')
    expect(sent('POST /api/account/second-factor/recovery-codes')[0].body).toEqual({ current_password: 'geheim' })
    expect(wrapper.findAll('[data-testid="recovery-code"]')).toHaveLength(2)
    await wrapper.get('[data-testid="recovery-done"]').trigger('click')

    await wrapper.get('[data-testid="disable-factor"]').trigger('click')
    expect(wrapper.get<HTMLInputElement>('#factor-password').element.value).toBe('')
    await wrapper.get('#factor-password').setValue('geheim')
    await submit(wrapper, '[data-testid="factor-password-form"]')
    expect(sent('POST /api/account/second-factor/disable')).toHaveLength(1)
    expect(session.user?.second_factor.enabled).toBe(false)
  })

  it('beendet andere Sitzungen nach einer Rückfrage', async () => {
    replies['DELETE /api/account/other-sessions'] = { status: 200, body: { message: 'Auf allen anderen Geräten bist du jetzt abgemeldet.' } }
    const { wrapper } = await open('/account', AccountView)
    await wrapper.get('[data-testid="end-sessions"]').trigger('click')
    expect(sent('DELETE /api/account/other-sessions')).toHaveLength(0)
    answerConfirm(true)
    await flushPromises()
    expect(sent('DELETE /api/account/other-sessions')).toHaveLength(1)
    expect(wrapper.text()).toContain('Auf allen anderen Geräten')
  })

  it('erklärt die Pflicht und leitet andere Seiten hierher um', async () => {
    session.user = me({ second_factor: { ...OFF, setup_required: true } })
    const { wrapper } = await open('/account', AccountView)
    expect(wrapper.get('[data-testid="factor-required"]').text()).toContain('Betreiber brauchen')
    await appRouter.push('/templates')
    expect(appRouter.currentRoute.value.path).toBe('/account')
    session.user = me({ second_factor: ON })
    await appRouter.push('/account?ok=1')
    await appRouter.push('/templates')
    expect(appRouter.currentRoute.value.path).toBe('/templates')
  })
})

describe('Pflicht mitten in der Arbeit', () => {
  it('führt zum eigenen Konto, sobald die Plattform den zweiten Faktor verlangt', async () => {
    await appRouter.push('/templates')
    replies['GET /api/stations'] = refused(403, 'second_factor_setup_required', 'Betreiber brauchen einen zweiten Faktor.')
    replies['GET /api/me'] = { status: 200, body: me({ second_factor: { ...OFF, setup_required: true } }) }
    replies['GET /api/meta'] = { status: 200, body: session.meta }
    await expect(api('GET', '/api/stations')).rejects.toThrow('Betreiber brauchen')
    await vi.waitFor(() => expect(appRouter.currentRoute.value.path).toBe('/account'))
    expect(session.user?.second_factor.setup_required).toBe(true)
  })
})

describe('QR-Code', () => {
  it('zeichnet dunkle Punkte auf hellem Grund mit Ruhezone und Beschreibung', () => {
    const wrapper = mount(QrCode, { props: { value: URI, label: 'QR-Code für die App' } })
    const [, , width] = wrapper.get('svg').attributes('viewBox')!.split(' ').map(Number)
    expect(width).toBeGreaterThanOrEqual(21 + 8)
    expect(wrapper.get('svg').attributes('role')).toBe('img')
    expect(wrapper.get('title').text()).toBe('QR-Code für die App')
    expect(wrapper.get('path').attributes('d')).toMatch(/^M4 4h1v1h-1z/)
  })
})

describe('Konten', () => {
  it('zeigt Sender, Rollen, letzte Anmeldung und Schutz', async () => {
    replies['GET /api/accounts'] = { status: 200, body: { accounts: [account(), account({ id: 'a2', name: 'Mia', email: 'mia@example.org', is_operator: true, is_self: true, memberships: [], second_factor: false, passkeys: 2 })] } }
    const { wrapper } = await open('/accounts', AccountsView)
    const rows = wrapper.findAll('[data-testid="account-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Visador Radio (Sender-Admin)')
    expect(rows[0].text()).toContain('noch nie')
    expect(rows[0].text()).toContain('Zweiter Faktor')
    expect(rows[1].text()).toContain('Betreiber')
    expect(rows[1].text()).toContain('2 Passkeys')
    expect(rows[1].find('[data-testid="account-lock"]').exists(), 'Das eigene Konto lässt sich nicht sperren.').toBe(false)
    expect(rows[1].find('[data-testid="factor-reset"]').exists()).toBe(false)
  })

  it('sperrt nach einer Rückfrage und gibt wieder frei', async () => {
    replies['GET /api/accounts'] = { status: 200, body: { accounts: [account()] } }
    replies['POST /api/accounts/a1/lock'] = { status: 200, body: account({ locked_at: '2026-12-25T10:00:00+00:00' }) }
    replies['POST /api/accounts/a1/unlock'] = { status: 200, body: account() }
    const { wrapper } = await open('/accounts', AccountsView)
    await wrapper.get('[data-testid="account-lock"]').trigger('click')
    expect(confirmState.request?.lines.join(' ')).toContain('Anna Team')
    expect(sent('POST /api/accounts/a1/lock')).toHaveLength(0)
    answerConfirm(true)
    await flushPromises()
    expect(wrapper.get('[data-testid="account-row"]').text()).toContain('gesperrt')
    await wrapper.get('[data-testid="account-unlock"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="account-row"]').text()).not.toContain('gesperrt')
  })

  it('setzt den zweiten Faktor zurück und zeigt den Grund, wenn es nicht geht', async () => {
    replies['GET /api/accounts'] = { status: 200, body: { accounts: [account()] } }
    replies['POST /api/accounts/a1/second-factor/reset'] = [refused(409, 'second_factor_missing', 'Dieses Konto hat keinen zweiten Faktor mehr.'), { status: 200, body: account({ second_factor: false }) }]
    const { wrapper } = await open('/accounts', AccountsView)
    for (let i = 0; i < 2; i++) {
      await wrapper.get('[data-testid="factor-reset"]').trigger('click')
      answerConfirm(true)
      await flushPromises()
      if (i === 0) expect(wrapper.get('[role="alert"]').text()).toContain('keinen zweiten Faktor mehr')
    }
    expect(wrapper.find('[data-testid="factor-reset"]').exists()).toBe(false)
  })
})

describe('Protokoll', () => {
  it('nennt den zweiten Faktor bei der Anmeldung', () => {
    const entry = (data: Record<string, unknown>) => ({ id: '1', actor: 'Mia', action: 'auth.login', subject_type: 'user', subject_id: null, data, created_at: '2026-12-25T10:00:00Z' })
    expect(details(entry({ method: 'password', second_factor: 'code' }))).toBe('mit Passwort · Code aus der App')
    expect(details(entry({ method: 'password', second_factor: 'recovery_code' }))).toBe('mit Passwort · Wiederherstellungscode')
  })
})
