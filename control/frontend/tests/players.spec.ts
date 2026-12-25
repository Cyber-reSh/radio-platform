import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PlayersTab from '../src/views/station/PlayersTab.vue'
import { contrastWarning, embedCodes, targetWarnings } from '../src/lib/players'
import type { RadioPlayer } from '../src/player/element'
import type { PlayerOptions } from '../src/player/types'
import type { PlayersResponse, PlayerWidget, StationDetail } from '../src/types'

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail
const defaults: PlayerOptions = {
  style: 'glass', form: 'capsule', corner: 'bottom-right', offset: 16, theme: 'auto', accent: '#ff375f', background: null,
  logo: true, cover: true, meter: 'level', history: true, history_length: 5, listeners: false, volume: 80,
  stream: 'aac-high', fallback_stream: 'mp3', button_text: 'Live hören', host: null, show: true, hls: false,
}
const player: PlayerWidget = { id: '0190a0b0-0000-7000-8000-000000000001', name: 'Seitenleiste', src: 'hlsports', enabled: true, options: { ...defaults, form: 'card' }, created_at: '', updated_at: '' }
const embed: PlayersResponse['embed'] = { base_url: 'https://visador.out.radio.test', hosts: [], version: '0.9.0', integrity: 'sha384-abc' }
const streams = { streams: [
  { template: 'aac-high', name: 'AAC 96', codec: 'aac', bitrate: 96, enabled: true },
  { template: 'mp3', name: 'MP3 128', codec: 'mp3', bitrate: 128, enabled: true },
] }

type Call = { method: string; url: string; body: unknown }
function respond(routes: Record<string, { status?: number; body: unknown }>, calls: Call[]): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const route = routes[`${method} ${url}`] ?? routes[url]
    if (!route) return new Response('{}', { status: 200, headers: { 'Content-Type': 'application/json' } })
    return new Response(JSON.stringify(route.body), { status: route.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

function list(players: PlayerWidget[]): PlayersResponse {
  return { players, defaults, limits: { max_per_station: 20, history_max: 20 }, embed }
}

beforeEach(() => {
  vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('maybe')
})
afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks() })

describe('Baukasten für Player', () => {
  it('legt einen Player mit AAC und MP3 als Ersatz an', async () => {
    const calls: Call[] = []
    respond({
      '/api/stations/visador/players': { body: list([]) },
      '/api/stations/visador/streams': { body: streams },
      'POST /api/stations/visador/players': { status: 201, body: { ...player, options: defaults } },
    }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    expect(wrapper.text()).toContain('Noch kein Player angelegt')
    await wrapper.get('[data-testid="player-create"]').trigger('click')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST')!
    expect(post.body).toEqual({ name: 'Player', options: { stream: 'aac-high', fallback_stream: 'mp3' } })
    expect(wrapper.get('[data-testid="players-message"]').text()).toContain('Der Player ist angelegt')
    wrapper.unmount()
  })

  it('zeigt Änderungen am Cover sofort in der Vorschau, ohne zu speichern', async () => {
    const calls: Call[] = []
    respond({ '/api/stations/visador/players': { body: list([player]) }, '/api/stations/visador/streams': { body: streams } }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    const el = wrapper.get('radio-player').element as RadioPlayer
    const root = () => el.shadowRoot!.querySelector('.rp') as HTMLElement
    expect(root().dataset.cover).toBe('on')
    expect(root().dataset.form).toBe('card')
    await wrapper.get('[data-testid="player-cover"]').setValue(false)
    await flushPromises()
    expect(root().dataset.cover).toBe('off')
    expect(calls.some((c) => c.method === 'PATCH')).toBe(false)
    expect(el.hasAttribute('data-floating')).toBe(false)
    wrapper.unmount()
  })

  it('speichert nur geänderte Felder', async () => {
    const calls: Call[] = []
    respond({
      '/api/stations/visador/players': { body: list([player]) },
      '/api/stations/visador/streams': { body: streams },
      [`PATCH /api/stations/visador/players/${player.id}`]: { body: { ...player, options: { ...player.options, cover: false } } },
    }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    await wrapper.get('[data-testid="player-cover"]').setValue(false)
    await wrapper.get('form.rp-builder').trigger('submit')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH')!
    expect(patch.body).toEqual({ options: { cover: false } })
    expect(wrapper.get('[data-testid="players-message"]').text()).toContain('Gespeichert')
    wrapper.unmount()
  })

  it('zeigt die Meldung der API am Feld', async () => {
    const calls: Call[] = []
    const message = 'Die Kennung hlsports nutzt schon ein anderer Player. Wähle eine andere.'
    respond({
      '/api/stations/visador/players': { body: list([player]) },
      '/api/stations/visador/streams': { body: streams },
      [`PATCH /api/stations/visador/players/${player.id}`]: { status: 422, body: { error: { code: 'src_taken', message, fields: { src: message } } } },
    }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    await wrapper.get('#player-src').setValue('anders')
    await wrapper.get('form.rp-builder').trigger('submit')
    await flushPromises()
    expect(wrapper.get('#player-src').attributes('aria-invalid')).toBe('true')
    expect(wrapper.text()).toContain(message)
    wrapper.unmount()
  })

  it('baut den Einbettungscode in drei Fassungen', () => {
    const codes = embedCodes(player, embed)
    expect(codes.current).toBe(`<script src="https://visador.out.radio.test/player.js" data-player="${player.id}" async></script>`)
    expect(codes.pinned).toContain('src="https://visador.out.radio.test/player-0.9.0.js"')
    expect(codes.pinned).toContain('integrity="sha384-abc" crossorigin="anonymous"')
    expect(codes.popup).toContain(`href="https://visador.out.radio.test/player/${player.id}"`)
    const own = embedCodes({ ...player, options: { ...player.options, host: 'listen.visador.example', button_text: 'Hör <rein>' } }, { ...embed, hosts: ['listen.visador.example'] })
    expect(own.current).toContain('https://listen.visador.example/player.js')
    expect(own.popup).toContain('Hör &lt;rein&gt;')
    expect(embedCodes(player, { ...embed, integrity: null }).pinned).toBeNull()
  })

  it('nimmt für den Code die Hörer-Adresse, wenn die Domain des Players entfernt ist', () => {
    const lost = { ...player, options: { ...player.options, host: 'listen.visador.example' } }
    expect(embedCodes(lost, embed).current).toContain('src="https://visador.out.radio.test/player.js"')
  })

  it('sagt, was gilt, wenn Domain oder Stream des Players fehlen', () => {
    const running = [{ template: 'mp3' }, { template: 'aac-high' }]
    expect(targetWarnings(defaults, embed, running)).toEqual([])
    const [domain] = targetWarnings({ ...defaults, host: 'listen.visador.example' }, embed, running)
    expect(domain).toContain('Die Domain listen.visador.example ist entfernt oder gerade nicht bereit.')
    expect(domain).toContain('Hörer-Adresse visador.out.radio.test')
    expect(targetWarnings({ ...defaults, host: 'listen.visador.example' }, { ...embed, hosts: ['listen.visador.example'] }, running)).toEqual([])
    expect(targetWarnings(defaults, embed, [{ template: 'mp3' }])[0]).toContain('Der Stream aac-high ist abgeschaltet. Der Player spielt solange einen anderen Stream')
    expect(targetWarnings(defaults, embed, [])[0]).toContain('Die Streams aac-high und mp3 sind abgeschaltet. Der Player bleibt stumm')
  })

  it('zeigt eine entfernte Domain im Formular und lässt andere Felder speichern', async () => {
    const calls: Call[] = []
    const lost = { ...player, options: { ...player.options, host: 'listen.visador.example' } }
    respond({
      '/api/stations/visador/players': { body: list([lost]) },
      '/api/stations/visador/streams': { body: streams },
      [`PATCH /api/stations/visador/players/${player.id}`]: { body: { ...lost, name: 'Fußzeile' } },
    }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    expect(wrapper.get('[data-testid="player-targets"]').text()).toContain('listen.visador.example')
    expect(wrapper.get('#player-host').text()).toContain('listen.visador.example (nicht erreichbar)')
    await wrapper.get('#player-name').setValue('Fußzeile')
    await wrapper.get('form.rp-builder').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')!.body).toEqual({ name: 'Fußzeile' })
    wrapper.unmount()
  })

  it('warnt bei zu wenig Kontrast mit Wert und Mindestwert', () => {
    expect(contrastWarning({ ...defaults, theme: 'dark', background: '#fed329' })).toBe('Die Schrift auf dieser Farbe hat nur 1,4:1 Kontrast, nötig sind 4,5:1. Der Player wählt dann selbst helle oder dunkle Schrift.')
    expect(contrastWarning({ ...defaults, theme: 'light', background: '#fed329' })).toBeNull()
    expect(contrastWarning({ ...defaults, style: 'station', accent: '#fed329', theme: 'auto' })).toContain('nötig sind 4,5:1')
    expect(contrastWarning(defaults)).toBeNull()
  })

  it('zeigt die Kontrastwarnung im Formular', async () => {
    const calls: Call[] = []
    respond({ '/api/stations/visador/players': { body: list([{ ...player, options: { ...player.options, style: 'station', accent: '#fed329' } }]) }, '/api/stations/visador/streams': { body: streams } }, calls)
    const wrapper = mount(PlayersTab, { props: { station, manage: true }, attachTo: document.body })
    await flushPromises()
    expect(wrapper.get('[data-testid="contrast-warning"]').text()).toContain('nötig sind 4,5:1')
    wrapper.unmount()
  })
})
