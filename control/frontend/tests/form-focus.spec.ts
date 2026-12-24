import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import PlayersTab from '../src/views/station/PlayersTab.vue'
import ProgrammeTab from '../src/views/station/ProgrammeTab.vue'
import SharedReportView from '../src/views/SharedReportView.vue'
import StationsView from '../src/views/StationsView.vue'
import SwitchDialog from '../src/views/station/SwitchDialog.vue'
import TemplatesView from '../src/views/TemplatesView.vue'
import { defineComponent, h, ref } from 'vue'
import { session } from '../src/session'
import type { StationDetail } from '../src/types'

// Issue 199: Öffnet sich ein Formular, steht der Fokus im ersten Feld; schließt es sich, wieder auf dem Knopf.
const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail
const template = { slug: 'mp3', name: 'MP3 128', codec: 'mp3', bitrate: 128, samplerate: 44100, channels: 2, aac_profile: null, sort: 1, format_label: 'MP3 128', passthrough_when_source_matches: false, add_to_new_stations: true }
const show = { id: 's1', name: 'Morgenshow', description: null, slots: [], exceptions: [] }

function respond(routes: Record<string, unknown>): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const body = routes[`${init?.method ?? 'GET'} ${url}`] ?? routes[url.split('?')[0]!] ?? {}
    return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

const router = (component: object) => createRouter({ history: createMemoryHistory(), routes: [{ path: '/:any(.*)*', component }] })
function active(): string {
  const element = document.activeElement
  if (!element || element === document.body) return 'kein Fokus'
  return element.id || element.textContent!.trim()
}

/** Klickt wie ein Mensch: Der Browser setzt den Fokus dabei auf den Knopf. */
async function press(wrapper: VueWrapper, text: string): Promise<void> {
  const button = wrapper.findAll('button').find((b) => b.text() === text)
  if (!button) throw new Error(`Knopf „${text}“ fehlt`)
  ;(button.element as HTMLElement).focus()
  await button.trigger('click')
  await flushPromises()
}

enableAutoUnmount(afterEach)

describe('Fokus beim Öffnen und Schließen von Formularen', () => {
  beforeEach(() => {
    session.user = { id: 'u1', email: 'chef@example.org', is_operator: true } as unknown as typeof session.user
  })
  afterEach(() => {
    session.user = null
    vi.unstubAllGlobals()
  })

  async function stations(path: string): Promise<VueWrapper> {
    respond({ '/api/stations': { stations: [] } })
    const r = router(StationsView)
    await r.push(path)
    const wrapper = mount(StationsView, { attachTo: document.body, global: { plugins: [r] } })
    await flushPromises()
    return wrapper
  }

  it('Neuer Sender: ins Feld Name und zurück auf den Knopf', async () => {
    const wrapper = await stations('/stations')
    await press(wrapper, 'Neuer Sender')
    expect(active()).toBe('station-name')
    await press(wrapper, 'Abbrechen')
    expect(active()).toBe('Neuer Sender')
  })

  it('Neuer Sender aus der Übersicht: Das Formular ist gleich offen und der Fokus steht im Feld', async () => {
    await stations('/stations?new=1')
    expect(active()).toBe('station-name')
  })

  it('Stream-Format: neu und bearbeiten, zurück auf den jeweiligen Knopf', async () => {
    respond({ '/api/stream-templates': { templates: [template], mp3_bitrates: { 44100: [128] } } })
    const wrapper = mount(TemplatesView, { attachTo: document.body, global: { plugins: [router(TemplatesView)] } })
    await flushPromises()
    await press(wrapper, 'Neues Format')
    expect(active()).toBe('tpl-name')
    await press(wrapper, 'Abbrechen')
    expect(active()).toBe('Neues Format')
    await press(wrapper, 'MP3 128 bearbeiten')
    expect(active()).toBe('tpl-name')
    await press(wrapper, 'Abbrechen')
    expect(active()).toBe('MP3 128 bearbeiten')
  })

  it('Sendung und Ausnahme: ins erste Feld und zurück', async () => {
    respond({ '/api/stations/visador/shows': { shows: [show] }, '/api/stations/visador/programme': { occurrences: [] } })
    const wrapper = mount(ProgrammeTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    await press(wrapper, 'Sendung anlegen')
    expect(active()).toBe('show-name')
    await press(wrapper, 'Abbrechen')
    expect(active()).toBe('Sendung anlegen')
    await press(wrapper, 'Ausnahme')
    expect(document.activeElement!.closest('form')!.textContent).toContain('Ausnahme für Morgenshow')
    await press(wrapper, 'Abbrechen')
    expect(active()).toBe('Ausnahme')
  })

  it('Player anlegen: ins erste Feld des Baukastens', async () => {
    const options = {
      style: 'glass', form: 'card', corner: 'bottom-right', offset: 16, theme: 'auto', accent: '#ff375f', background: null,
      logo: true, cover: true, meter: 'level', history: true, history_length: 5, listeners: false, volume: 80,
      stream: 'mp3', fallback_stream: null, button_text: 'Live hören', host: null,
    }
    respond({
      '/api/stations/visador/players': { players: [], limits: { max_per_station: 5 }, embed: { base_url: 'https://stream.radio.example', hosts: [], version: '1', integrity: null } },
      '/api/stations/visador/streams': { streams: [{ template: 'mp3', name: 'MP3 128', codec: 'mp3', enabled: true }] },
      'POST /api/stations/visador/players': { id: 'p1', name: 'Player', src: 'website', enabled: true, options },
    })
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    await press(wrapper, 'Player anlegen')
    expect(active()).toBe('player-style')
  })

  it('Klang umschalten: Nach dem Schließen steht der Fokus wieder auf dem Knopf', async () => {
    const host = defineComponent(() => {
      const open = ref(false)
      return () => [
        h('button', { onClick: () => (open.value = true) }, 'Bearbeitung einschalten …'),
        open.value ? h(SwitchDialog, { slug: 'visador', stationName: 'Visador', target: true, restarts: false, listeners: 0, onClose: () => (open.value = false) }) : null,
      ]
    })
    const wrapper = mount(host, { attachTo: document.body })
    await press(wrapper, 'Bearbeitung einschalten …')
    wrapper.get<HTMLInputElement>('[data-testid="mode-at"]').element.focus()
    await wrapper.get('dialog').trigger('cancel')
    await flushPromises()
    expect(wrapper.find('dialog').exists()).toBe(false)
    expect(active()).toBe('Bearbeitung einschalten …')
  })

  it('Freigabeseite: auch mit unvollständigem Link gibt es eine Überschrift erster Ordnung', async () => {
    const r = router(SharedReportView)
    await r.push('/shared')
    const wrapper = mount(SharedReportView, { attachTo: document.body, global: { plugins: [r] } })
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Dieser Link ist unvollständig')
    expect(wrapper.findAll('h1').map((x) => x.text())).toEqual(['Mediadaten'])
  })
})
