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
  }
}

describe('LiveTab', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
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
    expect(alert.text()).toContain('Die Quelle sendet AAC-LC 128 kbps, eingetragen ist MP3.')
    expect(alert.text()).toContain('Passe das Format der Quelle')
    wrapper.unmount()
  })

  it('zeigt Icons mit Textalternative für Quelle und Encoder', async () => {
    respond(live({ source_connected: false, encoder_state: 'restarting' }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    const source = wrapper.get('[data-testid="live-source"]')
    expect(source.find('svg').attributes('aria-hidden')).toBe('true')
    expect(source.text()).toBe('Quelle getrennt')
    expect(source.classes()).toContain('rp-status--error')
    expect(wrapper.get('[data-testid="live-encoder"]').classes()).toContain('rp-status--warn')
    wrapper.unmount()
  })

  it('warnt bei veralteten Daten', async () => {
    respond(live({ updated_at: new Date(Date.now() - 300_000).toISOString() }))
    const wrapper = mount(LiveTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="live-stale"]').text()).toContain('vor 5 Minuten')
    wrapper.unmount()
  })
})
