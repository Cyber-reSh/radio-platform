import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import FallbackCard from '../src/views/station/FallbackCard.vue'
import ReserveCard from '../src/views/station/ReserveCard.vue'
import SourceTab from '../src/views/station/SourceTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import type { Connection, StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

type Call = { method: string; url: string; body: unknown }

function respond(routes: Record<string, { status?: number; body: unknown }>): Call[] {
  const calls: Call[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const route = routes[`${method} ${url}`] ?? { body: {} }
    return new Response(JSON.stringify(route.body), { status: route.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))
  return calls
}

function station(overrides: Partial<StationDetail> = {}): StationDetail {
  return {
    slug: 'visador', name: 'Visador Radio', enabled: true, source_mode: 'push', streams: 1, source_protocol: 'icecast', pull_url: null,
    source_codec: 'mp3', source_bitrate: 128, source_format_mismatch: false, detected_format: null, harbor_port: 8100, alert_emails: [],
    fallback: null, reserve_mode: 'off', reserve_pull_url: null, ...overrides,
  }
}

function connection(reserve: Connection['reserve'] = null): Connection {
  return {
    ingest: { host: 'ingest.example.org', port: 443, tls: true }, ingest_legacy: null, direct: null, host: 'ingest.example.org',
    port: 8100, shoutcast_port: 8101, mount: '/live', user: 'source', password: 'geheim-1', protocol: 'icecast', source_mode: 'push', reserve,
  }
}

const access = { mount: '/reserve', user: 'source', password: 'geheim-2' }

describe('Reservequelle (#176)', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('richtet nach einer Rückfrage einen zweiten Stream zum Abholen ein', async () => {
    const calls = respond({})
    const wrapper = mount(ReserveCard, { props: { station: station(), manage: true, connection: connection() } })
    const button = wrapper.get('button[type="submit"]')
    expect(button.attributes('disabled')).toBeDefined()

    await wrapper.get('#reserve-mode').setValue('pull')
    await wrapper.get('#reserve-url').setValue('https://example.org/reserve.mp3')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request?.lines.join(' ')).toContain('Der Encoder von Visador Radio startet dafür neu.')
    expect(calls.filter((c) => c.method === 'PATCH')).toEqual([])

    answerConfirm(true)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toEqual([{ method: 'PATCH', url: '/api/stations/visador', body: { reserve_mode: 'pull', reserve_pull_url: 'https://example.org/reserve.mp3' } }])
    expect(wrapper.text()).toContain('Die Plattform holt den Stream ab jetzt dauerhaft ab')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('zeigt eine abgelehnte Adresse am Feld', async () => {
    respond({ 'PATCH /api/stations/visador': { status: 422, body: { error: { code: 'validation', message: 'Das ist der eigene Stream dieses Senders.', fields: { reserve_pull_url: 'Der eigene Stream taugt nicht als Reserve.' } } } } })
    const wrapper = mount(ReserveCard, { props: { station: station(), manage: true, connection: connection() } })
    await wrapper.get('#reserve-mode').setValue('pull')
    await wrapper.get('#reserve-url').setValue('https://visador.example.org/mp3')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    answerConfirm(true)
    await flushPromises()
    expect(wrapper.text()).toContain('Der eigene Stream taugt nicht als Reserve.')
    expect(wrapper.get('#reserve-url').attributes('aria-invalid')).toBe('true')
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('zeigt die Zugangsdaten des zweiten Sendeprogramms erst nach dem Speichern und erneuert das Passwort', async () => {
    const calls = respond({ 'POST /api/stations/visador/reserve-password': { body: { password: 'geheim-3', message: 'Das neue Passwort der Reservequelle gilt ab sofort.' } } })
    const fresh = mount(ReserveCard, { props: { station: station(), manage: true, connection: connection() } })
    await fresh.get('#reserve-mode').setValue('push')
    expect(fresh.find('[data-testid="reserve-access"]').exists()).toBe(false)
    expect(fresh.text()).toContain('Nach dem Speichern stehen hier die Zugangsdaten')

    const wrapper = mount(ReserveCard, { props: { station: station({ reserve_mode: 'push' }), manage: true, connection: connection(access) } })
    const facts = wrapper.get('[data-testid="reserve-access"]')
    expect(facts.text()).toContain('/reserve')
    expect(facts.text()).toContain('ingest.example.org')
    expect(facts.text()).not.toContain('geheim-2')
    await facts.get('.bc-button--secondary').trigger('click')
    await flushPromises()
    expect(confirmState.request?.lines.join(' ')).toContain('Bis dahin fehlt die Reserve.')
    answerConfirm(true)
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url === '/api/stations/visador/reserve-password')).toBe(true)
    expect(wrapper.text()).toContain('Das neue Passwort der Reservequelle gilt ab sofort.')
  })

  it('zeigt Lesenden den Stand ohne Knöpfe und ohne Zugangsdaten', () => {
    const wrapper = mount(ReserveCard, { props: { station: station({ reserve_mode: 'push' }), manage: false, connection: null } })
    expect(wrapper.get('#reserve-mode').attributes('disabled')).toBeDefined()
    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.find('[data-testid="reserve-access"]').exists()).toBe(false)
  })

  it('steht im Reiter „Zuspielung“ und lädt die Zugangsdaten nach dem Einrichten neu', async () => {
    const routes: Record<string, { body: unknown }> = { 'GET /api/stations/visador/connection': { body: connection() } }
    const calls = respond(routes)
    const wrapper = mount(SourceTab, { props: { station: station(), manage: true } })
    await flushPromises()
    await wrapper.get('#reserve-mode').setValue('push')
    routes['GET /api/stations/visador/connection'] = { body: connection(access) }
    await wrapper.get('[data-testid="reserve"] form').trigger('submit')
    await flushPromises()
    answerConfirm(true)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'GET' && c.url.endsWith('/connection'))).toHaveLength(2)
    expect(wrapper.get('[data-testid="reserve-access"]').text()).toContain('/reserve')
  })

  it('ordnet das Ersatzprogramm hinter der Reservequelle ein', () => {
    const plain = mount(FallbackCard, { props: { station: station(), manage: true } })
    expect(plain.text()).toContain('getrennt ist oder nur Stille sendet, etwa')
    const behind = mount(FallbackCard, { props: { station: station({ reserve_mode: 'pull' }), manage: true } })
    expect(behind.text()).toContain('nur Stille sendet und auch die Reservequelle fehlt, etwa')
    expect(behind.text()).toContain('Fällt auch die Reservequelle aus, hören die Hörer Stille.')
  })
})
