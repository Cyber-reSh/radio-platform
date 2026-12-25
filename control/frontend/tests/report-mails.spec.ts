import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ReportMails from '../src/views/station/ReportMails.vue'
import ReportsTab from '../src/views/station/ReportsTab.vue'
import ReportMailView from '../src/views/ReportMailView.vue'
import { formatDateTime } from '../src/format'
import type { StationDetail } from '../src/types'

const confirm = vi.hoisted(() => vi.fn(async () => true))
vi.mock('../src/lib/confirm', async (original) => ({ ...(await original<object>()), confirmAction: confirm }))
const hash = vi.hoisted(() => ({ value: `#${'a'.repeat(64)}` }))
vi.mock('vue-router', async (original) => ({ ...(await original<object>()), useRoute: () => ({ hash: hash.value, params: {}, query: {} }) }))

const station = { slug: 'visador', name: 'Visador Radio' } as StationDetail
const SPAM = 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.'
const recipient = (email: string, extra = {}) => ({ id: email, email, unsubscribed_at: null, last_mail: null, ...extra })
let answers: Record<string, () => Response>
const requests: string[] = []
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
const plan = (extra = {}) => ({ active: true, send_day: 10, earliest_day: 8, last_send_day: 28, next: { at: '2027-01-10T08:00:00+01:00', period: '2026-12' }, link_days: 30, recipients: [recipient('werbung@autohaus.example')], ...extra })

beforeEach(() => {
  requests.length = 0
  confirm.mockClear()
  hash.value = `#${'a'.repeat(64)}`
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${url}`
    requests.push(`${key} ${init?.body ?? ''}`.trim())
    return (answers[key] ?? (() => json({ error: { code: 'unexpected', message: key } }, 500)))()
  }))
})
afterEach(() => vi.unstubAllGlobals())

async function open() {
  const wrapper = mount(ReportMails, { props: { station } })
  await flushPromises()
  return wrapper
}

describe('Mediadaten per Mail (#181)', () => {
  const base = '/api/stations/visador/report-mail'

  it('nennt den nächsten Versand mit Monat', async () => {
    answers = { [`GET ${base}`]: () => json(plan()) }
    const wrapper = await open()
    expect(wrapper.get('[data-testid="report-mail-next"]').text()).toBe(`Nächster Versand: ${formatDateTime('2027-01-10T08:00:00+01:00')}, mit den Zahlen für Dezember 2026.`)
    expect(wrapper.findAll('#report-mail-day option').map((o) => o.text())[0]).toBe('8. des Monats')
  })

  it('sagt, wenn der Versand läuft und niemand eingetragen ist', async () => {
    answers = { [`GET ${base}`]: () => json(plan({ recipients: [recipient('a@b.example', { unsubscribed_at: '2026-12-01T10:00:00+01:00' })] })) }
    const wrapper = await open()
    expect(wrapper.get('[data-testid="report-mail-next"]').text()).toBe('Trag mindestens einen Empfänger ein, damit etwas rausgeht.')
    expect(wrapper.text()).toContain('Abgemeldet am')
    expect(wrapper.find('.bc-button--danger').exists()).toBe(false)
  })

  it('zeigt je Empfänger, was aus der letzten Mail wurde', async () => {
    answers = { [`GET ${base}`]: () => json(plan({ recipients: [
      recipient('gut@b.example', { last_mail: { period: '2026-11', sent_at: '2026-12-10T08:00:00+01:00', state: 'sent' } }),
      recipient('kaputt@b.example', { last_mail: { period: '2026-11', sent_at: null, state: 'failed' } }),
    ] })) }
    const text = (await open()).text()
    expect(text).toContain('November 2026 verschickt am')
    expect(text).toContain('November 2026 ließ sich nicht zustellen. Prüfe die Adresse.')
  })

  it('trägt Empfänger ein und zeigt den Grund, wenn das nicht geht', async () => {
    answers = {
      [`GET ${base}`]: () => json(plan({ recipients: [] })),
      [`POST ${base}/recipients`]: () => json({ error: { code: 'recipient_unsubscribed', message: 'a@b.example hat sich abgemeldet.' } }, 409),
    }
    const wrapper = await open()
    await wrapper.get('#report-mail-email').setValue('a@b.example')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('a@b.example hat sich abgemeldet.')
    expect((wrapper.get('#report-mail-email').element as HTMLInputElement).value).toBe('a@b.example')

    answers[`POST ${base}/recipients`] = () => json(plan({ recipients: [recipient('a@b.example')] }), 201)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(requests.at(-1)).toBe(`POST ${base}/recipients {"email":"a@b.example"}`)
    expect(wrapper.get('tbody').text()).toContain('a@b.example')
    expect((wrapper.get('#report-mail-email').element as HTMLInputElement).value).toBe('')
  })

  it('bestätigt die Testmail mit dem Hinweis auf den Spam-Ordner', async () => {
    answers = { [`GET ${base}`]: () => json(plan()), [`POST ${base}/test`]: () => json({ message: 'Wir haben eine Testmail geschickt.' }, 202) }
    const wrapper = await open()
    await wrapper.get('[data-testid="report-mail-test"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="status"]').text()).toContain(SPAM)
  })
})

describe('Freigabelinks und Monatsmails (#181)', () => {
  const share = (id: string, label: string, by_mail: boolean) => ({ id, label, by_mail, period: '2026-11', created_by: 'x@y.example', created_at: '2026-12-10T08:00:00+01:00', expires_at: '2027-01-09T08:00:00+01:00', revoked_at: null, active: true })

  async function tab(shares: unknown[], manage: boolean) {
    const base = '/api/stations/visador'
    answers = {
      [`GET ${base}/stats/versions`]: () => json({ closed_until: null, versions: [] }),
      [`GET ${base}/shares`]: () => json({ shares }),
      [`GET ${base}/branding`]: () => json({ brand_color: null, default_brand_color: '#0a86ad', logo_url: null, logo_max_bytes: 1024 }),
      [`GET ${base}/report-mail`]: () => json(plan()),
    }
    const wrapper = mount(ReportsTab, { props: { station, manage }, global: { stubs: { RouterLink: true } } })
    await flushPromises()
    return wrapper
  }

  it('hält Links aus Mails eingeklappt und getrennt von den eigenen', async () => {
    const wrapper = await tab([share('1', 'Autohaus', false), share('2', 'werbung@moebel.example', true)], true)
    const folded = wrapper.get('[data-testid="mailed-shares"]')
    expect(folded.attributes('open')).toBeUndefined()
    expect(folded.get('summary').text()).toBe('Links aus Monatsmails (1)')
    expect(folded.text()).toContain('werbung@moebel.example')
    expect(folded.text()).not.toContain('Autohaus')
  })

  it('zeigt dem Team weder Empfänger noch Versand', async () => {
    const wrapper = await tab([share('1', 'Autohaus', false)], false)
    expect(wrapper.find('#report-mail-title').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mailed-shares"]').exists()).toBe(false)
    expect(requests.some((r) => r.includes('report-mail'))).toBe(false)
  })
})

describe('Abmelden über den Link in der Mail (#181)', () => {
  it('meldet erst auf Knopfdruck ab und wieder an', async () => {
    const info = { station: 'Visador Radio', email: 'werbung@autohaus.example', subscribed: true }
    answers = { 'GET /api/report-mail': () => json(info), 'PUT /api/report-mail': () => json({ ...info, subscribed: false }) }
    const wrapper = mount(ReportMailView)
    await flushPromises()
    expect(requests).toEqual(['GET /api/report-mail'])
    await wrapper.get('[data-testid="unsubscribe"]').trigger('click')
    await flushPromises()
    expect(requests.at(-1)).toBe('PUT /api/report-mail {"subscribed":false}')
    expect(wrapper.get('[role="status"]').text()).toContain('ist abgemeldet')
    expect(wrapper.find('[data-testid="resubscribe"]').exists()).toBe(true)
  })

  it('erklärt einen unvollständigen Link', async () => {
    hash.value = '#abc'
    const wrapper = mount(ReportMailView)
    await flushPromises()
    expect(requests).toEqual([])
    expect(wrapper.text()).toContain('Link')
  })
})
