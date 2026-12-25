import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import GeneralTab from '../src/views/station/GeneralTab.vue'
import PlayersTab from '../src/views/station/PlayersTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import type { PlayerOptions } from '../src/player/types'
import type { PlayerWidget, PlayersResponse, StationDetail } from '../src/types'

const HLS_URL = 'https://visador.out.radio.test/hls/live.m3u8'
function station(hls?: { enabled: boolean; available: boolean }): StationDetail {
  return { slug: 'visador', name: 'Visador Radio', enabled: true, alert_emails: [], hls: hls && { ...hls, url: HLS_URL } } as unknown as StationDetail
}

type Call = { method: string; url: string; body: Record<string, unknown> | null }
function respond(calls: Call[], routes: Record<string, { status?: number; body: unknown }> = {}): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const route = routes[`${method} ${url}`] ?? { body: url.endsWith('/live') ? { live: { listeners_total: 7 }, streams: [] } : {} }
    return new Response(JSON.stringify(route.body), { status: route.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); answerConfirm(false) })

describe('HLS-Schalter des Senders', () => {
  it('fragt vor dem Einschalten nach und speichert erst nach dem Ja', async () => {
    const calls: Call[] = []
    respond(calls)
    const wrapper = mount(GeneralTab, { props: { station: station({ enabled: false, available: true }), manage: true } })
    expect(wrapper.text()).toContain('rund 10 bis 20 Sekunden später')
    expect(wrapper.text()).not.toContain(HLS_URL)
    await wrapper.get('[data-testid="station-hls"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request?.title).toBe('HLS einschalten?')
    expect(confirmState.request?.lines.join(' ')).toContain('Encoder des Senders startet dafür neu')
    expect(confirmState.request?.lines.join(' ')).toContain('7')
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)
    answerConfirm(true)
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH')
    expect(patch?.url).toBe('/api/stations/visador')
    expect(patch?.body?.hls_enabled).toBe(true)
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('lässt den Schalter beim Nein, wie er war, und schickt nichts', async () => {
    const calls: Call[] = []
    respond(calls)
    const wrapper = mount(GeneralTab, { props: { station: station({ enabled: true, available: true }), manage: true } })
    expect(wrapper.text()).toContain('Adresse der HLS-Hauptliste')
    expect(wrapper.html()).toContain(HLS_URL)
    await wrapper.get('[data-testid="station-hls"]').setValue(false)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request?.title).toBe('HLS ausschalten?')
    answerConfirm(false)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)
  })

  it('schickt den Schalter nur mit, wenn er sich geändert hat', async () => {
    const calls: Call[] = []
    respond(calls)
    const wrapper = mount(GeneralTab, { props: { station: station({ enabled: true, available: true }), manage: true } })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request).toBeNull()
    const patch = calls.find((c) => c.method === 'PATCH')
    expect(patch?.body).not.toHaveProperty('hls_enabled')
  })

  it('sagt, wenn der Plattform der Schlüssel fehlt, und sperrt das Einschalten', () => {
    const wrapper = mount(GeneralTab, { props: { station: station({ enabled: false, available: false }), manage: true } })
    expect(wrapper.get('[data-testid="station-hls-unavailable"]').text()).toContain('fehlt der Schlüssel für HLS')
    expect(wrapper.get<HTMLInputElement>('[data-testid="station-hls"]').element.disabled).toBe(true)
    // Ohne Verwaltungsrechte ist der Schalter nur Anzeige.
    const readonly = mount(GeneralTab, { props: { station: station({ enabled: true, available: true }), manage: false } })
    expect(readonly.get<HTMLInputElement>('[data-testid="station-hls"]').element.disabled).toBe(true)
  })

  it('zeigt die Meldung der API am Schalter', async () => {
    const calls: Call[] = []
    respond(calls, { 'PATCH /api/stations/visador': { status: 422, body: { error: { code: 'invalid', message: 'HLS ist auf dieser Plattform noch nicht eingerichtet.', fields: { hls_enabled: 'Der Schlüssel für HLS fehlt auf der Plattform.' } } } } })
    const wrapper = mount(GeneralTab, { props: { station: station({ enabled: false, available: true }), manage: true } })
    await wrapper.get('[data-testid="station-hls"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    answerConfirm(true)
    await flushPromises()
    expect(wrapper.text()).toContain('Der Schlüssel für HLS fehlt auf der Plattform.')
    expect(wrapper.emitted('changed')).toBeUndefined()
  })
})

describe('HLS im Baukasten für Player', () => {
  const defaults: PlayerOptions = {
    style: 'glass', form: 'card', corner: 'bottom-right', offset: 16, theme: 'auto', accent: '#ff375f', background: null,
    logo: true, cover: true, meter: 'level', history: true, history_length: 5, listeners: false, volume: 80,
    stream: 'aac-high', fallback_stream: 'mp3', button_text: 'Live hören', host: null, show: true, hls: false,
  }
  const player: PlayerWidget = { id: '0190a0b0-0000-7000-8000-000000000001', name: 'Seitenleiste', src: 'hlsports', enabled: true, options: defaults, created_at: '', updated_at: '' }
  const list: PlayersResponse = { players: [player], defaults, limits: { max_per_station: 20, history_max: 20 }, embed: { base_url: 'https://visador.out.radio.test', hosts: [], version: '0.9.0', integrity: 'sha384-abc' } }
  const routes = {
    'GET /api/stations/visador/players': { body: list },
    'GET /api/stations/visador/streams': { body: { streams: [{ template: 'aac-high', name: 'AAC 96', codec: 'aac', bitrate: 96, enabled: true }, { template: 'mp3', name: 'MP3 128', codec: 'mp3', bitrate: 128, enabled: true }] } },
    'PATCH /api/stations/visador/players/0190a0b0-0000-7000-8000-000000000001': { body: { ...player, options: { ...defaults, hls: true } } },
  }

  it('speichert „HLS zuerst“, wenn der Sender HLS anbietet', async () => {
    vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('maybe')
    const calls: Call[] = []
    respond(calls, routes)
    const wrapper = mount(PlayersTab, { props: { station: station({ enabled: true, available: true }), manage: true }, attachTo: document.body })
    await flushPromises()
    expect(wrapper.text()).toContain('Der Player beginnt mit HLS')
    await wrapper.get('[data-testid="player-hls"]').setValue(true)
    await wrapper.get('[data-testid="player-save"]').trigger('click')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH')
    expect((patch?.body?.options as Record<string, unknown>).hls).toBe(true)
    wrapper.unmount()
  })

  it('sperrt die Option und nennt den Reiter, solange der Sender kein HLS hat', async () => {
    vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('maybe')
    respond([], routes)
    const wrapper = mount(PlayersTab, { props: { station: station({ enabled: false, available: true }), manage: true }, attachTo: document.body })
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>('[data-testid="player-hls"]').element.disabled).toBe(true)
    expect(wrapper.text()).toContain('Schalte es im Reiter „Allgemein“ ein')
    wrapper.unmount()
  })
})
