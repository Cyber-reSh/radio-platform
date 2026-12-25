import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import LiveTab from '../src/views/station/LiveTab.vue'
import type { LiveResponse, StationDetail } from '../src/types'

const station = { slug: 'visador', name: 'Visador Radio', source_codec: 'mp3' } as unknown as StationDetail

function respond(body: LiveResponse): void {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })))
}

function live(overrides: Partial<NonNullable<LiveResponse['live']>> = {}): LiveResponse {
  return {
    live: {
      listeners: { mp3: 7, 'aac-high': 3 },
      listeners_total: 10,
      peak_today: 12,
      source_connected: true,
      current_title: 'Mötley Crüe - Dr. Feelgood',
      detected_format: 'MP3 128 kbps',
      source_format_mismatch: false,
      encoder_state: 'running',
      encoder_restarts: 0,
      updated_at: new Date().toISOString(),
      ...overrides,
    },
    streams: [{ template: 'mp3', name: 'MP3 128', listeners: 7 }, { template: 'aac-high', name: 'AAC 128', listeners: 3 }],
    refresh_seconds: 10,
    stale_after_seconds: 30,
  }
}

describe('LiveTab', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('zeigt, was auf Sendung ist und ob die Reservequelle bereitsteht (#176)', async () => {
    const withReserve = { ...station, reserve_mode: 'push', fallback: { name: 'schleife.mp3', updated_at: null } } as unknown as StationDetail
    const texts = async (overrides: Partial<NonNullable<LiveResponse['live']>>): Promise<string[]> => {
      respond(live(overrides))
      const wrapper = mount(LiveTab, { props: { station: withReserve, manage: true } })
      await flushPromises()
      const found = ['live-on-air', 'live-reserve'].map((id) => wrapper.find(`[data-testid="${id}"]`)).map((e) => (e.exists() ? e.text() : ''))
      const hint = wrapper.find('[data-testid="live-silence-hint"]')
      wrapper.unmount()
      return [...found, hint.exists() ? hint.text() : '']
    }
    expect(await texts({ on_air: 'main', reserve_state: 'ready' })).toEqual(['Zuspielung', 'steht bereit', ''])
    expect(await texts({ on_air: 'main', reserve_state: 'silent' })).toEqual(['Zuspielung', 'verbunden, es kommt nur Stille', ''])
    expect(await texts({ on_air: 'main', reserve_state: 'disconnected' })).toEqual(['Zuspielung', 'Sendeprogramm nicht verbunden', ''])
    const taken = await texts({ on_air: 'reserve', reserve_state: 'ready', source_silent: true })
    expect(taken.slice(0, 2)).toEqual(['Reservequelle', 'auf Sendung'])
    expect(taken[2]).toContain('läuft die Reservequelle')
    expect((await texts({ on_air: 'fallback', reserve_state: 'off', source_connected: false })).slice(0, 2)).toEqual(['Ersatzprogramm „schleife.mp3“', ''])
  })

  it('zeigt abgelehnte Anmeldungen der Zuspielung mit Anzahl, Zeitraum und letzter Adresse (#59)', async () => {
    respond(live({ rejected_logins: 12, rejected_login_hours: 24, last_rejected_at: '2026-12-21T14:05:00+01:00', last_rejected_address: '203.0.113.9' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const line = wrapper.get('[data-testid="live-rejected-logins"]').text()
    expect(line).toContain('12 abgelehnte Anmeldungen in den letzten 24 Stunden, zuletzt')
    expect(line).toContain('von 203.0.113.9')
    expect(wrapper.text()).toContain('Stimmt das Passwort im Sendeprogramm?')
    wrapper.unmount()

    respond(live())
    const quiet = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(quiet.find('[data-testid="live-rejected-logins"]').exists()).toBe(false)
    quiet.unmount()
  })

  it('zeigt das Cover zum laufenden Titel, sonst ein Notensymbol an derselben Stelle', async () => {
    respond(live({ current_cover_url: 'https://is1.example/b/600x600bb.jpg' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const line = wrapper.get('[data-testid="live-title"]')
    expect(line.text()).toBe('Mötley Crüe - Dr. Feelgood')
    const cover = line.get('[data-testid="cover"]')
    expect(cover.attributes('src')).toBe('https://is1.example/b/600x600bb.jpg')
    expect(cover.attributes('referrerpolicy')).toBe('no-referrer')

    await cover.trigger('error')
    expect(line.find('[data-testid="cover"]').exists()).toBe(false)
    expect(line.find('[data-testid="cover-placeholder"]').exists()).toBe(true)
    wrapper.unmount()

    respond(live({ current_title: null }))
    const quiet = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(quiet.text()).toContain('kein Titel gemeldet')
    expect(quiet.find('[data-testid="cover-placeholder"]').exists()).toBe(false)
    quiet.unmount()
  })

  it('zeigt eine verbundene Quelle, die nur Stille sendet, als Störung mit nächstem Schritt', async () => {
    respond(live({ source_silent: true }))
    const push = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(push.get('[data-testid="live-source"]').text()).toContain('Sendeprogramm verbunden, es kommt nur Stille')
    expect(push.get('[data-testid="live-source"]').html()).toContain('error')
    expect(push.get('[data-testid="live-silence-hint"]').text()).toContain('richtige Ausgang')
    push.unmount()

    const pullStation = { ...station, source_mode: 'pull' } as unknown as StationDetail
    const pull = mount(LiveTab, { props: { station: pullStation, manage: true } })
    await flushPromises()
    expect(pull.get('[data-testid="live-source"]').text()).toContain('Stream der Quelle liefert nur Stille')
    expect(pull.get('[data-testid="live-silence-hint"]').text()).toContain('eingetragene Adresse')
    pull.unmount()

    respond(live({ source_silent: false }))
    const fine = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(fine.find('[data-testid="live-silence-hint"]').exists()).toBe(false)
    fine.unmount()
  })

  it('sagt, dass die letzte Änderung nicht läuft und die vorherige Fassung auf Sendung ist (#216)', async () => {
    respond(live({ encoder_fallback: 'beendet mit Exit-Code 1' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const alert = wrapper.get('[data-testid="live-fallback"]').text()
    expect(alert).toContain('Die letzte Änderung läuft nicht')
    expect(alert).toContain('(beendet mit Exit-Code 1)')
    expect(alert).toContain('Der Sender läuft mit der vorherigen Fassung weiter.')
    wrapper.unmount()

    respond(live({ encoder_fallback: null }))
    const fine = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(fine.find('[data-testid="live-fallback"]').exists()).toBe(false)
    fine.unmount()
  })

  it('zeigt Störungen im Datenstrom der Quelle mit Anzahl, Zeitraum und letztem Zeitpunkt (#3)', async () => {
    respond(live({ stream_errors: 3, stream_error_hours: 12, last_stream_error_at: '2026-12-21T14:05:00+01:00' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const line = wrapper.get('[data-testid="live-stream-errors"]')
    expect(line.text()).toContain('3 Störungen in den letzten 12 Stunden, zuletzt')
    expect(wrapper.text()).toContain('prüfe die Einstellungen des Sendeprogramms')
    wrapper.unmount()

    respond(live({ stream_errors: 1, stream_error_hours: 1, last_stream_error_at: null }))
    const single = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(single.get('[data-testid="live-stream-errors"]').text()).toBe('1 Störung in der letzten Stunde')
    single.unmount()

    respond(live())
    const quiet = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(quiet.find('[data-testid="live-stream-errors"]').exists()).toBe(false)
    quiet.unmount()
  })

  it('zeigt Hörer, Titel und Zustände', async () => {
    respond(live())
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="live-total"]').text()).toBe('10')
    expect(wrapper.text()).toContain('MP3 128')
    expect(wrapper.text()).toContain('Mötley Crüe - Dr. Feelgood')
    wrapper.unmount()
  })

  it('zeigt den Hinweis bei abweichendem Quellformat', async () => {
    respond(live({ source_format_mismatch: true, detected_format: 'AAC-LC 128 kbps' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const alert = wrapper.get('[data-testid="live-mismatch"]')
    expect(alert.text()).toContain('Die Zuspielung kommt als AAC-LC 128 kbps, eingetragen ist MP3.')
    expect(alert.text()).toContain('Passe das Format im Reiter „Zuspielung“ an.')
    wrapper.unmount()
  })

  it('zeigt Icons mit Textalternative für Quelle und Encoder', async () => {
    respond(live({ source_connected: false, encoder_state: 'restarting' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const source = wrapper.get('[data-testid="live-source"]')
    expect(source.find('svg').attributes('aria-hidden')).toBe('true')
    expect(source.text()).toBe('Zuspielung getrennt')
    expect(source.classes()).toContain('rp-status--error')
    expect(wrapper.get('[data-testid="live-encoder"]').classes()).toContain('rp-status--warn')
    wrapper.unmount()
  })

  it('benennt den Zustand einer abgeholten Quelle als Stream, den die Plattform abholt (#144)', async () => {
    const pull = { ...station, source_mode: 'pull' } as unknown as StationDetail
    respond(live({ source_connected: true }))
    const connected = mount(LiveTab, { props: { station: pull, manage: true } })
    await flushPromises()
    expect(connected.get('[data-testid="live-source"]').text()).toBe('Stream der Quelle wird abgeholt')
    expect(connected.get('[data-testid="live-source"]').classes()).toContain('rp-status--ok')
    connected.unmount()

    respond(live({ source_connected: false }))
    const lost = mount(LiveTab, { props: { station: pull, manage: true } })
    await flushPromises()
    expect(lost.get('[data-testid="live-source"]').text()).toBe('Stream der Quelle nicht erreichbar')
    expect(lost.get('[data-testid="live-source"]').classes()).toContain('rp-status--error')
    lost.unmount()

    respond(live({ source_connected: true }))
    const push = mount(LiveTab, { props: { station: { ...station, source_mode: 'push' } as unknown as StationDetail, manage: true } })
    await flushPromises()
    expect(push.get('[data-testid="live-source"]').text()).toBe('Sendeprogramm verbunden')
    push.unmount()
  })

  it('nimmt die Schwelle für veraltete Daten aus der Einstellung', async () => {
    respond({ ...live({ updated_at: new Date(Date.now() - 60_000).toISOString() }), stale_after_seconds: 120 })
    const relaxed = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(relaxed.find('[data-testid="live-stale"]').exists()).toBe(false)
    relaxed.unmount()

    respond({ ...live({ updated_at: new Date(Date.now() - 60_000).toISOString() }), stale_after_seconds: 30 })
    const strict = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(strict.find('[data-testid="live-stale"]').exists()).toBe(true)
    strict.unmount()
  })

  it('fragt nach dem Verlassen des Reiters nicht weiter ab', async () => {
    vi.useFakeTimers()
    respond(live())
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(fetch).toHaveBeenCalledTimes(1)
    vi.useRealTimers()
  })

  it('warnt bei veralteten Daten', async () => {
    respond(live({ updated_at: new Date(Date.now() - 300_000).toISOString() }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="live-stale"]').text()).toContain('vor 5 Minuten')
    wrapper.unmount()
  })
})
