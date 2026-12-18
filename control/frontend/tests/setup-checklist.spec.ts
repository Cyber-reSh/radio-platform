import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import SetupChecklist from '../src/views/station/SetupChecklist.vue'
import type { LiveResponse, StationDetail } from '../src/types'

function station(overrides: Partial<StationDetail> = {}): StationDetail {
  return { slug: 'visador', name: 'Visador Radio', source_mode: 'push', fallback: null, ...overrides } as unknown as StationDetail
}

function respond(connected: boolean | null): void {
  const body: LiveResponse = {
    live: connected === null ? null : {
      listeners: {}, listeners_total: 0, peak_today: 0, source_connected: connected, current_title: null, detected_format: null,
      source_format_mismatch: false, encoder_state: 'running', encoder_restarts: 0, updated_at: new Date().toISOString(),
    },
    streams: [],
    refresh_seconds: 10,
    stale_after_seconds: 30,
  }
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })))
}

async function render(s: StationDetail = station()) {
  const wrapper = mount(SetupChecklist, { props: { station: s }, global: { stubs: { RouterLink: RouterLinkStub } } })
  await flushPromises()

  return wrapper
}

describe('Einrichtungsliste', () => {
  beforeEach(() => localStorage.clear())
  afterEach(() => vi.unstubAllGlobals())

  it('führt einen neuen Sender durch drei Schritte, der erste führt zur Zuspielung', async () => {
    respond(null)
    const wrapper = await render()
    expect(wrapper.get('[role="status"]').text()).toBe('0 von 3 erledigt')
    expect(wrapper.findAll('.rp-setup__title').map((t) => t.text())).toEqual(['Sendeprogramm verbinden', 'Ersatzprogramm hochladen (empfohlen)', 'Hörer-Adressen weitergeben'])
    expect(wrapper.get('[data-testid="setup-connect"]').findComponent(RouterLinkStub).props('to')).toBe('/stations/visador/source')
    expect(wrapper.get('[data-testid="setup-connect"]').text()).toContain('Noch nichts angekommen')
  })

  it('hakt die Verbindung selbst ab, sobald das Programm ankommt', async () => {
    respond(false)
    let wrapper = await render()
    expect(wrapper.get('[data-testid="setup-connect"]').text()).toContain('Wartet auf das Programm')
    respond(true)
    wrapper = await render()
    expect(wrapper.get('[data-testid="setup-connect"]').classes()).toContain('rp-setup__step--done')
    expect(wrapper.get('[data-testid="setup-connect"]').text()).toContain('Programm kommt an')
    expect(wrapper.get('[role="status"]').text()).toBe('1 von 3 erledigt')
  })

  it('nennt beim Abholen eines Streams den passenden Schritt', async () => {
    respond(null)
    const wrapper = await render(station({ source_mode: 'pull' } as Partial<StationDetail>))
    expect(wrapper.get('[data-testid="setup-connect"] .rp-setup__title').text()).toBe('Stream zum Abholen eintragen')
  })

  it('erkennt ein hinterlegtes Ersatzprogramm', async () => {
    respond(null)
    const wrapper = await render(station({ fallback: { name: 'kennung.mp3', updated_at: null } }))
    expect(wrapper.get('[data-testid="setup-fallback"]').text()).toContain('Hinterlegt: kennung.mp3')
  })

  it('merkt sich je Sender das Abhaken der Hörer-Adressen und schließt die Liste, wenn alles erledigt ist', async () => {
    respond(true)
    let wrapper = await render(station({ fallback: { name: 'kennung.mp3', updated_at: null } }))
    await wrapper.get('[data-testid="setup-addresses"] button').trigger('click')
    expect(wrapper.get('h2').text()).toBe('Einrichtung abgeschlossen')
    expect(localStorage.getItem('rp.setup.visador.addresses')).toBe('1')
    expect(localStorage.getItem('rp.setup.luebeck.addresses')).toBeNull()
    await wrapper.findAll('.bc-panel__foot button').at(-1)!.trigger('click')
    expect(wrapper.find('[data-testid="setup-checklist"]').exists()).toBe(false)
    wrapper = await render()
    expect(wrapper.find('[data-testid="setup-checklist"]').exists()).toBe(false)
  })
})
