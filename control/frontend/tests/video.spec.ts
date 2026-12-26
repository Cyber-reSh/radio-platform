import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import VideoTab from '../src/views/station/VideoTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { embedCode, ladderLines, qualityLabel, videoStatus } from '../src/lib/video'
import type { StationDetail, VideoState, VideoStats } from '../src/types'

enableAutoUnmount(afterEach)

const STATION = { slug: 'visador', name: 'Visador Radio', enabled: true } as unknown as StationDetail
const PAGE = 'https://visador.out.radio.test/player/video'

function state(over: Partial<VideoState> = {}): VideoState {
  return {
    available: true, unavailable_reason: null, enabled: false, key_set: false, ladder: null, platform_ladder: ['1080:6000', '720:3000', '480:1200'],
    ingest: {
      rtmp: { url: 'rtmp://ingest.radio.test:1935/live/visador?token=<Streamschlüssel>', server: 'rtmp://ingest.radio.test:1935/live', stream_key: 'visador?token=<Streamschlüssel>' },
      srt: { url: 'srt://ingest.radio.test:8890?streamid=publish:live/visador:key:<Streamschlüssel>' },
    },
    watch_url: 'https://visador.out.radio.test/video/live.m3u8', page_url: PAGE,
    connected: false, connected_at: null, protocol: null, last_rejected: null, ...over,
  }
}

function stats(over: Partial<VideoStats> = {}): VideoStats {
  return {
    station: 'visador', from: '2026-12-01', to: '2026-12-25', definitions: { min_session_duration_seconds: 60, session_gap_seconds: 20 },
    totals: { sessions: 0, viewers: 0, watch_seconds: 0, average_duration_seconds: 0, peak_concurrent: 0 }, qualities: [], days: [], ...over,
  }
}

type Call = { method: string; url: string; body: Record<string, unknown> | null }
function respond(calls: Call[], routes: Record<string, { status?: number; body: unknown }>): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const route = routes[`${method} ${url.split('?')[0]}`] ?? { status: 500, body: { error: { code: 'missing', message: `Kein Testfall für ${method} ${url}.` } } }
    return new Response(JSON.stringify(route.body), { status: route.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); answerConfirm(false) })

describe('Hilfen für Video', () => {
  it('nennt den Zustand des Kanals', () => {
    expect(videoStatus({ available: false, enabled: true, connected: true })).toEqual({ state: 'off', label: 'Nicht eingerichtet' })
    expect(videoStatus({ available: true, enabled: false, connected: false })).toEqual({ state: 'off', label: 'Ausgeschaltet' })
    expect(videoStatus({ available: true, enabled: true, connected: false })).toEqual({ state: 'warn', label: 'Wartet auf Bild' })
    expect(videoStatus({ available: true, enabled: true, connected: true })).toEqual({ state: 'ok', label: 'Auf Sendung' })
  })

  it('liest die Qualitäten aus dem Feld und beschriftet sie', () => {
    expect(ladderLines(' 720:3000 \n\n480 : 1200, 360:800;')).toEqual(['720:3000', '480:1200', '360:800'])
    expect(ladderLines('  \n')).toEqual([])
    expect(qualityLabel('720:3000')).toBe('720p mit 3000 kbit/s')
    expect(qualityLabel('hoch')).toBe('hoch')
  })

  it('baut den Code zum Einbetten und maskiert den Namen des Senders', () => {
    expect(embedCode(PAGE, 'Visador Radio')).toBe(`<iframe src="${PAGE}" title="Live-Bild von Visador Radio" style="width:100%;aspect-ratio:16/9;border:0" allow="autoplay; fullscreen" allowfullscreen></iframe>`)
    expect(embedCode(PAGE, 'Rock & "Pop" <live>')).toContain('title="Live-Bild von Rock &amp; &quot;Pop&quot; &lt;live>"')
  })
})

describe('Reiter Video', () => {
  it('führt vom Streamschlüssel zum Einschalten', async () => {
    const calls: Call[] = []
    const withKey = state({ key_set: true, key: 'abc123', ingest: { rtmp: { url: 'rtmp://ingest.radio.test:1935/live/visador?token=abc123', server: 'rtmp://ingest.radio.test:1935/live', stream_key: 'visador?token=abc123' }, srt: { url: 'srt://ingest.radio.test:8890?streamid=publish:live/visador:key:abc123' } } })
    respond(calls, {
      'GET /api/stations/visador/video': { body: state() },
      'GET /api/stations/visador/video/stats': { body: stats() },
      'POST /api/stations/visador/video/key': { body: { ...withKey, message: 'Der Streamschlüssel steht nur jetzt hier.' } },
      'PATCH /api/stations/visador/video': { body: { ...withKey, key: undefined, enabled: true } },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="video-status"]').text()).toBe('Ausgeschaltet')
    expect(wrapper.get<HTMLInputElement>('[data-testid="video-enabled"]').element.disabled).toBe(true)
    expect(wrapper.text()).toContain('Erzeuge zuerst einen Streamschlüssel')
    expect(wrapper.get('[data-testid="video-key-hidden"]').text()).toBe('Noch gibt es keinen Streamschlüssel.')
    expect(wrapper.text()).toContain('1080p mit 6000 kbit/s, 720p mit 3000 kbit/s, 480p mit 1200 kbit/s')

    // Der erste Schlüssel braucht keine Rückfrage; er steht verdeckt da und lässt sich kopieren.
    await wrapper.get('[data-testid="video-new-key"]').trigger('click')
    await flushPromises()
    expect(confirmState.request).toBeNull()
    expect(wrapper.get('[data-testid="video-notice"]').text()).toContain('Der Streamschlüssel steht nur jetzt hier.')
    expect(wrapper.get('[data-testid="video-ingest"]').findAll('[data-testid="copy-masked"]')).toHaveLength(2)
    expect(wrapper.get('[data-testid="video-ingest"]').text()).not.toContain('abc123')
    expect(wrapper.find('[data-testid="video-key-hidden"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="video-new-key"]').text()).toBe('Neuen Streamschlüssel erzeugen')

    const toggle = wrapper.get<HTMLInputElement>('[data-testid="video-enabled"]')
    expect(toggle.element.disabled).toBe(false)
    await toggle.setValue(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ enabled: true })
    expect(wrapper.get('[data-testid="video-status"]').text()).toBe('Wartet auf Bild')
    expect(wrapper.get('[data-testid="video-notice"]').text()).toContain('Video ist eingeschaltet')
  })

  it('fragt vor einem neuen Schlüssel und vor dem Ausschalten einer laufenden Übertragung nach', async () => {
    const calls: Call[] = []
    const live = state({ enabled: true, key_set: true, connected: true, connected_at: '2026-12-25T18:00:00+01:00', protocol: 'rtmp' })
    respond(calls, {
      'GET /api/stations/visador/video': { body: live },
      'GET /api/stations/visador/video/stats': { body: stats() },
      'PATCH /api/stations/visador/video': { body: { ...live, enabled: false, connected: false } },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="video-status"]').text()).toBe('Auf Sendung')
    expect(wrapper.text()).toContain('über RTMP')
    expect(wrapper.get('[data-testid="video-key-hidden"]').text()).toContain('Ist er verloren, erzeuge einen neuen.')

    await wrapper.get('[data-testid="video-new-key"]').trigger('click')
    await flushPromises()
    expect(confirmState.request?.title).toBe('Neuen Streamschlüssel erzeugen?')
    answerConfirm(false)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'POST')).toHaveLength(0)

    await wrapper.get('[data-testid="video-enabled"]').setValue(false)
    await flushPromises()
    expect(confirmState.request?.title).toBe('Video ausschalten?')
    expect(confirmState.request?.lines.join(' ')).toContain('Der Hörfunk läuft unverändert weiter.')
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)
    answerConfirm(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ enabled: false })
    expect(wrapper.get('[data-testid="video-status"]').text()).toBe('Ausgeschaltet')
  })

  it('speichert eigene Qualitäten, zeigt die Ablehnung am Feld und kehrt leer zur Plattform zurück', async () => {
    const calls: Call[] = []
    const message = '„720“ ist keine Qualität. Schreib Bildhöhe und Bitrate, etwa 720:3000.'
    respond(calls, {
      'GET /api/stations/visador/video': { body: state({ key_set: true, ladder: ['720:2500'] }) },
      'GET /api/stations/visador/video/stats': { body: stats() },
      'PATCH /api/stations/visador/video': { status: 422, body: { error: { code: 'invalid_input', message, fields: { ladder: message } } } },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: true } })
    await flushPromises()
    const field = wrapper.get<HTMLTextAreaElement>('[data-testid="video-ladder"]')
    expect(field.element.value).toBe('720:2500')
    await field.setValue('720\n480:1200')
    await wrapper.get('form.rp-stack').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ ladder: ['720', '480:1200'] })
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(wrapper.text()).toContain(message)

    respond(calls, { 'PATCH /api/stations/visador/video': { body: state({ key_set: true }) } })
    await field.setValue('  ')
    await wrapper.get('form.rp-stack').trigger('submit')
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').pop()?.body).toEqual({ ladder: null })
    expect(wrapper.get('[data-testid="video-notice"]').text()).toContain('wieder die Qualitäten der Plattform')
  })

  it('zeigt Adressen für Zuschauer und lädt die Vorschau erst auf Wunsch', async () => {
    respond([], {
      'GET /api/stations/visador/video': { body: state({ enabled: true, key_set: true }) },
      'GET /api/stations/visador/video/stats': { body: stats() },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: true } })
    await flushPromises()
    const watch = wrapper.get('[data-testid="video-watch"]')
    expect(watch.text()).toContain(PAGE)
    expect(watch.text()).toContain('https://visador.out.radio.test/video/live.m3u8')
    expect(watch.text()).toContain(`<iframe src="${PAGE}"`)
    expect(wrapper.find('iframe').exists()).toBe(false)
    await wrapper.get('[data-testid="video-preview-toggle"]').trigger('click')
    expect(wrapper.get('[data-testid="video-preview"]').attributes('src')).toBe(`${PAGE}?src=preview`)
    await wrapper.get('[data-testid="video-preview-toggle"]').trigger('click')
    expect(wrapper.find('iframe').exists()).toBe(false)
  })

  it('sagt, wenn Video auf der Plattform fehlt oder die letzte Anmeldung scheiterte', async () => {
    respond([], {
      'GET /api/stations/visador/video': { body: state({ available: false, unavailable_reason: 'Der Betreiber hat die Annahme von Video nicht eingerichtet (VIDEO_ENABLED).', key_set: true, last_rejected: { at: '2026-12-25T17:55:00+01:00', code: 'video_key_wrong', message: 'Der Streamschlüssel stimmt nicht. Kopier ihn neu aus der Oberfläche.' } }) },
      'GET /api/stations/visador/video/stats': { body: stats() },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="video-unavailable"]').text()).toContain('VIDEO_ENABLED')
    expect(wrapper.get('[data-testid="video-rejected"]').text()).toContain('Der Streamschlüssel stimmt nicht.')
    expect(wrapper.get('[data-testid="video-status"]').text()).toBe('Nicht eingerichtet')
    expect(wrapper.get<HTMLInputElement>('[data-testid="video-enabled"]').element.disabled).toBe(true)
    expect(wrapper.get<HTMLButtonElement>('[data-testid="video-preview-toggle"]').element.disabled).toBe(true)
  })

  it('zeigt Zuschauerzahlen auch ohne Verwaltungsrecht und lädt sie für einen neuen Zeitraum neu', async () => {
    const calls: Call[] = []
    respond(calls, {
      'GET /api/stations/visador/video/stats': { body: stats({
        totals: { sessions: 12, viewers: 9, watch_seconds: 19800, average_duration_seconds: 1650, peak_concurrent: 4 },
        qualities: [{ quality: '720p', segments: 3100, share_percent: 77.5 }, { quality: '480p', segments: 900, share_percent: 22.5 }],
        days: [{ day: '2026-12-24', sessions: 12, viewers: 9, watch_seconds: 19800 }],
      }) },
    })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: false } })
    await flushPromises()
    expect(calls.map((c) => c.url.split('?')[0])).toEqual(['/api/stations/visador/video/stats'])
    expect(wrapper.find('[data-testid="video-status"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="video-kpi-viewers"]').text()).toContain('9')
    expect(wrapper.get('[data-testid="video-kpi-watch"]').text()).toContain('5,5')
    expect(wrapper.get('[data-testid="video-kpi-average"]').text()).toContain('27 Min. 30 Sek.')
    expect(wrapper.get('[data-testid="video-kpi-peak"]').text()).toContain('4')
    expect(wrapper.get('[data-testid="video-qualities"]').text()).toContain('77,5 %')
    expect(wrapper.get('[data-testid="video-days"]').text()).toContain('24.12.2026')

    await wrapper.get('#video-from').setValue('2026-11-01')
    await wrapper.get('#video-from').trigger('change')
    await flushPromises()
    expect(calls.pop()?.url).toContain('from=2026-11-01')
  })

  it('erklärt einen Zeitraum ohne Zuschauer', async () => {
    respond([], { 'GET /api/stations/visador/video/stats': { body: stats() } })
    const wrapper = mount(VideoTab, { props: { station: STATION, manage: false } })
    await flushPromises()
    expect(wrapper.get('[data-testid="video-stats-empty"]').text()).toBe('In diesem Zeitraum hat niemand zugesehen. Gezählt wird, wer mindestens 1 Min. 00 Sek. zusieht.')
  })
})
