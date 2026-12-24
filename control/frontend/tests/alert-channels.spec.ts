import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import AlertChannels from '../src/views/station/AlertChannels.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import type { AlertChannel, StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail
const base = '/api/stations/visador/alert-channels'
const fresh: AlertChannel = { id: 'c1', type: 'ntfy', label: null, target: 'ntfy.sh/radio-visador-x', enabled: true, last_delivered_at: null, last_failed_at: null, last_error: null }
const works: AlertChannel = { ...fresh, id: 'c2', type: 'telegram', label: 'Bereitschaft', target: '-100123', last_delivered_at: '2026-12-24T12:00:00+01:00' }
const broken: AlertChannel = { ...fresh, id: 'c3', type: 'webhook', target: 'hooks.example.org', last_failed_at: '2026-12-24T12:00:00+01:00', last_error: 'hooks.example.org hat den Alarm abgelehnt (HTTP 500).' }

type Call = { method: string; url: string; body: Record<string, unknown> | null }
function respond(routes: Record<string, () => { status?: number; body?: unknown }>): Call[] {
  const calls: Call[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: typeof init?.body === 'string' ? JSON.parse(init.body) : null })
    const { status = 200, body = {} } = routes[`${method} ${url}`]?.() ?? {}
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  }))
  return calls
}

async function open(channels: AlertChannel[], routes: Record<string, () => { status?: number; body?: unknown }> = {}) {
  const calls = respond({ [`GET ${base}`]: () => ({ body: { channels, ntfy_server: 'https://push.example.org' } }), ...routes })
  const wrapper = mount(AlertChannels, { props: { station, manage: true } })
  await flushPromises()
  return { wrapper, calls }
}

// Issue 174: Alarme kommen auch auf dem Handy an, und ein kaputter Kanal fällt auf.
describe('Kanäle für Alarme', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('zeigt je Kanal, ob zuletzt etwas ankam, und nennt den Grund eines Fehlschlags', async () => {
    const { wrapper } = await open([fresh, works, broken])
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0]!.text()).toContain('ntfy.sh/radio-visador-x')
    expect(rows[0]!.find('.rp-status--warn').attributes('title')).toContain('Noch nicht getestet')
    expect(rows[1]!.text()).toContain('Bereitschaft')
    expect(rows[1]!.find('.rp-status--ok').attributes('title')).toContain('24.12.2026')
    expect(rows[2]!.find('.rp-status--error').exists()).toBe(true)
    expect(rows[2]!.text()).toContain('HTTP 500')
  })

  it('schlägt für ntfy ein zufälliges Thema und den Server aus den Einstellungen vor', async () => {
    const { wrapper, calls } = await open([], { [`POST ${base}`]: () => ({ status: 201, body: { ...fresh, target: 'push.example.org/radio-visador-x' } }) })
    const topic = (wrapper.get('#channel-topic').element as HTMLInputElement).value
    expect(topic).toMatch(/^radio-visador-[a-z0-9]{12}$/)
    expect((wrapper.get('#channel-server').element as HTMLInputElement).value).toBe('https://push.example.org')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ type: 'ntfy', label: '', server: 'https://push.example.org', topic, token: '' })
    expect(wrapper.get('[role="status"]').text()).toContain('push.example.org/radio-visador-x')
    // Ein zweiter Kanal bekommt ein eigenes Thema.
    expect((wrapper.get('#channel-topic').element as HTMLInputElement).value).not.toBe(topic)
  })

  it('zeigt je Dienst nur dessen Felder und den Fehler am Feld', async () => {
    const { wrapper, calls } = await open([], { [`POST ${base}`]: () => ({ status: 422, body: { error: { code: 'invalid_input', message: 'Das ist kein Bot-Token.', fields: { bot_token: 'Erwartet wird ein Token von @BotFather.' } } } }) })
    await wrapper.get('#channel-type').setValue('telegram')
    expect(wrapper.find('#channel-topic').exists()).toBe(false)
    await wrapper.get('#channel-bot-token').setValue('abc')
    await wrapper.get('#channel-chat').setValue('42')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ type: 'telegram', label: '', bot_token: 'abc', chat_id: '42' })
    expect(wrapper.get('#channel-bot-token-error').text()).toContain('@BotFather')
    await wrapper.get('#channel-type').setValue('webhook')
    expect(wrapper.find('#channel-url').exists()).toBe(true)
    expect(wrapper.find('#channel-bot-token').exists()).toBe(false)
  })

  it('schickt einen Testalarm und lädt danach den Zustand neu, auch nach einem Fehlschlag', async () => {
    let channels = [fresh]
    const { wrapper, calls } = await open([], {
      [`GET ${base}`]: () => ({ body: { channels, ntfy_server: 'https://ntfy.sh' } }),
      [`POST ${base}/c1/test`]: () => {
        channels = [{ ...fresh, last_error: 'ntfy.sh hat innerhalb von 10 Sekunden nicht geantwortet.', last_failed_at: '2026-12-24T12:00:00+01:00' }]
        return { status: 502, body: { error: { code: 'channel_failed', message: 'ntfy.sh hat innerhalb von 10 Sekunden nicht geantwortet.' } } }
      },
    })
    await wrapper.get('button[title="Testalarm an ntfy.sh/radio-visador-x schicken"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('nicht geantwortet')
    expect(calls.map((c) => c.method)).toEqual(['GET', 'POST', 'GET'])
    expect(wrapper.find('.rp-status--error').exists()).toBe(true)
  })

  it('entfernt einen Kanal erst nach der Rückfrage', async () => {
    const { wrapper, calls } = await open([works], { [`DELETE ${base}/c2`]: () => ({ body: { message: 'Über -100123 kommen keine Alarme mehr.' } }) })
    await wrapper.get('button[title="Bereitschaft entfernen"]').trigger('click')
    await flushPromises()
    expect(confirmState.request).not.toBeNull()
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false)
    answerConfirm(true)
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE')).toBe(true)
    expect(wrapper.get('[role="status"]').text()).toContain('keine Alarme mehr')
  })
})
