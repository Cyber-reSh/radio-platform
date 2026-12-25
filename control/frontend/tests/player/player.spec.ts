import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { RadioPlayer } from '../../src/player/element'
import { StreamPlayer } from '../../src/player/audio'
import { contrastRatio, readableOn } from '../../src/player/contrast'
import { Meter } from '../../src/player/meter'
import { isNowPlaying } from '../../src/player/feed'
import { config, playing } from './fixtures'

beforeAll(() => {
  if (!customElements.get('radio-player')) customElements.define('radio-player', RadioPlayer)
})

let canPlay: Record<string, string>
beforeEach(() => {
  canPlay = { 'audio/aac': 'maybe', 'audio/mpeg': 'probably' }
  vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockImplementation((type: string) => (canPlay[type] ?? '') as CanPlayTypeResult)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined)
  vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(() => undefined)
  vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => undefined)
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(playing), { status: 200 })))
})

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  vi.useRealTimers()
  document.body.innerHTML = ''
})

function mount(options = {}, form?: string): RadioPlayer {
  const el = document.createElement('radio-player') as RadioPlayer
  if (form) el.dataset.form = form
  document.body.append(el)
  el.config = config(options)
  return el
}

const q = <T extends Element>(el: RadioPlayer, selector: string): T => el.shadowRoot!.querySelector(selector) as T

describe('Player: Darstellung', () => {
  it('renders all styles and forms', () => {
    for (const style of ['glass', 'console', 'station'] as const) {
      for (const form of ['bar', 'capsule', 'card', 'button'] as const) {
        const el = mount({ style, form })
        const root = q<HTMLElement>(el, '.rp')
        expect(root.dataset.style).toBe(style)
        expect(root.dataset.form).toBe(form)
        expect(el.hasAttribute('data-floating')).toBe(form === 'bar' || form === 'capsule')
        el.remove()
      }
    }
  })

  it('zeigt mit Cover das Cover und ohne Cover das Logo oder die Initialen', () => {
    const el = mount({ cover: true })
    el.nowPlaying = playing
    expect(q<HTMLImageElement>(el, '.cover').hidden).toBe(false)
    expect(q<HTMLImageElement>(el, '.cover').getAttribute('src')).toBe('https://img.example/dreams.jpg')
    el.config = config({ cover: false })
    el.nowPlaying = playing
    expect(q<HTMLImageElement>(el, '.cover').hidden).toBe(true)
    expect(q<HTMLElement>(el, '.mono').textContent).toBe('VR')
    expect(q<HTMLElement>(el, '.rp').dataset.cover).toBe('off')
  })

  it('shows station when no track', () => {
    const el = mount()
    el.nowPlaying = { ...playing, track: null, history: [] }
    expect(q<HTMLElement>(el, '.title').textContent).toBe('Visador Radio')
    expect(el.shadowRoot!.textContent).not.toContain('undefined')
    expect(el.shadowRoot!.textContent).not.toContain('null')
    expect(q<HTMLImageElement>(el, '.cover').hidden).toBe(true)
    expect(q<HTMLElement>(el, '.hist-wrap').hidden).toBe(true)
  })

  it('zeigt Titel, Verlauf und Hörerzahl nur, wenn eingeschaltet', () => {
    const el = mount({ listeners: true })
    el.nowPlaying = playing
    expect(q<HTMLElement>(el, '.title').textContent).toBe('Dreams')
    expect(q<HTMLElement>(el, '.artist').textContent).toBe('Fleetwood Mac')
    expect(q<HTMLElement>(el, '.history').textContent).toContain('Blinding Lights')
    expect(q<HTMLElement>(el, '.listeners').textContent).toBe('1.284 hören gerade')
    el.config = config({ listeners: false })
    el.nowPlaying = playing
    expect(q<HTMLElement>(el, '.listeners').textContent).toBe('')
  })

  it('setzt Titel als Text, nie als HTML', () => {
    const el = mount()
    el.nowPlaying = { ...playing, track: { ...playing.track!, title: '<img src=x onerror=alert(1)>' } }
    expect(q<HTMLElement>(el, '.title').textContent).toBe('<img src=x onerror=alert(1)>')
    expect(q(el, '.title img')).toBeNull()
  })

  it('picks readable text color', () => {
    expect(readableOn('#fed329')).toBe('#111114')
    expect(readableOn('#1b1c1e')).toBe('#ffffff')
    expect(contrastRatio('#ffffff', '#000000')).toBeCloseTo(21, 0)
    const el = mount({ style: 'station', accent: '#fed329' })
    expect(q<HTMLElement>(el, '.rp').style.getPropertyValue('--rp-on-accent')).toBe('#111114')
    expect(q<HTMLElement>(el, '.rp').dataset.theme).toBe('light')
  })

  it('legt schwebende Formen in die gewählte Ecke', () => {
    const el = mount({ form: 'capsule', corner: 'top-left', offset: 24 })
    expect(el.style.top).toBe('24px')
    expect(el.style.left).toBe('24px')
    const bar = mount({ form: 'bar', corner: 'bottom-right' })
    expect(bar.style.bottom).toBe('0px')
    expect(bar.style.left).toBe('0px')
  })
})

describe('Player: Wiedergabe', () => {
  it('spielt AAC und nimmt MP3, wenn der Browser kein AAC kann', () => {
    const audio = new Audio()
    const c = config()
    const withAac = new StreamPlayer(audio, c.streams['aac-high']!, c.streams.mp3!, [1], () => undefined)
    expect(withAac.source()?.type).toBe('audio/aac')
    canPlay['audio/aac'] = ''
    const withoutAac = new StreamPlayer(new Audio(), c.streams['aac-high']!, c.streams.mp3!, [1], () => undefined)
    expect(withoutAac.source()?.url).toContain('/mp3?src=hlsports')
  })

  it('retries with configured delays then fails', async () => {
    vi.useFakeTimers()
    const audio = new Audio()
    const states: string[] = []
    const player = new StreamPlayer(audio, { url: 'https://s.test/mp3', type: 'audio/mpeg' }, null, [1, 2], (s) => states.push(s))
    await player.start()
    expect(player.state).toBe('loading')
    audio.dispatchEvent(new Event('error'))
    expect(player.state).toBe('retrying')
    await vi.advanceTimersByTimeAsync(1000)
    audio.dispatchEvent(new Event('error'))
    expect(player.state).toBe('retrying')
    await vi.advanceTimersByTimeAsync(2000)
    audio.dispatchEvent(new Event('error'))
    expect(player.state).toBe('failed')
    expect(HTMLMediaElement.prototype.play).toHaveBeenCalledTimes(3)
  })

  it('zeigt nach dem letzten Versuch den Hinweis mit Knopf', async () => {
    vi.useFakeTimers()
    const el = mount({ fallback_stream: null }, 'card')
    el.config = { ...config({ fallback_stream: null }), timing: { ...config().timing, retry_delays: [] } }
    q<HTMLButtonElement>(el, '.play').click()
    await vi.advanceTimersByTimeAsync(0)
    ;(el as unknown as { audio: HTMLAudioElement }).audio.dispatchEvent(new Event('error'))
    expect(q<HTMLElement>(el, '.rp').dataset.state).toBe('failed')
    expect(q<HTMLElement>(el, '.failed-text').textContent).toBe('Der Stream ist gerade nicht erreichbar. Wir versuchen es gleich noch einmal.')
    expect(q<HTMLElement>(el, '.retry').textContent).toBe('Erneut versuchen')
  })

  it('verbindet bei einem Dekodierfehler beim Start sofort neu und bleibt bei AAC (#79)', async () => {
    const audio = new Audio()
    const play = vi.spyOn(audio, 'play').mockResolvedValue()
    const c = config()
    const states: string[] = []
    const player = new StreamPlayer(audio, c.streams['aac-high']!, c.streams.mp3!, [5], (s) => states.push(s), 2)
    const decodeError = () => {
      Object.defineProperty(audio, 'error', { configurable: true, value: { code: 3 } })
      audio.dispatchEvent(new Event('error'))
    }
    await player.start()
    decodeError()
    await Promise.resolve()
    expect(play).toHaveBeenCalledTimes(2)
    expect(audio.src).toContain(c.streams['aac-high']!.url)
    expect(audio.src).toContain('_r=')
    decodeError()
    await Promise.resolve()
    expect(play).toHaveBeenCalledTimes(3)
    expect(audio.src).toContain(c.streams['aac-high']!.url)
    // Nach den sofortigen Versuchen gilt der bisherige Weg: Ersatz-Stream.
    decodeError()
    await Promise.resolve()
    expect(audio.src).toContain(c.streams.mp3!.url)

    // Läuft der Stream einmal, zählen die sofortigen Versuche wieder von vorn.
    const fresh = new Audio()
    // Der Spion sitzt auf der gemeinsamen Methode aller Audio-Elemente; deshalb ab hier neu zählen.
    const freshPlay = vi.spyOn(fresh, 'play').mockResolvedValue()
    freshPlay.mockClear()
    const again = new StreamPlayer(fresh, c.streams['aac-high']!, c.streams.mp3!, [5], () => undefined, 1)
    await again.start()
    Object.defineProperty(fresh, 'error', { configurable: true, value: { code: 3 } })
    fresh.dispatchEvent(new Event('error'))
    await Promise.resolve()
    fresh.dispatchEvent(new Event('playing'))
    fresh.dispatchEvent(new Event('error'))
    await Promise.resolve()
    expect(freshPlay).toHaveBeenCalledTimes(3)
    expect(fresh.src).toContain(c.streams['aac-high']!.url)

    // Andere Fehler (Netz) und Player ohne sofortige Versuche: wie bisher gleich auf den Ersatz.
    const net = new Audio()
    vi.spyOn(net, 'play').mockResolvedValue()
    const plain = new StreamPlayer(net, c.streams['aac-high']!, c.streams.mp3!, [5], () => undefined, 2)
    await plain.start()
    Object.defineProperty(net, 'error', { configurable: true, value: { code: 2 } })
    net.dispatchEvent(new Event('error'))
    await Promise.resolve()
    expect(net.src).toContain(c.streams.mp3!.url)
  })

  it('wechselt beim ersten Fehler von AAC sofort auf den Ersatz', async () => {
    const audio = new Audio()
    const c = config()
    const player = new StreamPlayer(audio, c.streams['aac-high']!, c.streams.mp3!, [5], () => undefined)
    await player.start()
    expect(audio.src).toContain('/aac-high')
    audio.dispatchEvent(new Event('error'))
    await Promise.resolve()
    expect(audio.src).toContain('/mp3')
  })

  it('keyboard controls', async () => {
    const el = mount({ volume: 50 })
    const audio = (el as unknown as { audio: HTMLAudioElement }).audio
    expect(audio.volume).toBe(0.5)
    const panel = q<HTMLElement>(el, '.panel')
    panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, composed: true }))
    expect(audio.volume).toBe(0.45)
    panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'm', bubbles: true, composed: true }))
    expect(audio.muted).toBe(true)
    panel.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true, composed: true }))
    await Promise.resolve()
    expect(HTMLMediaElement.prototype.play).toHaveBeenCalled()
    expect(q<HTMLButtonElement>(el, '.play').getAttribute('aria-label')).toBe('Wiedergabe anhalten')
  })

  it('merkt sich die Lautstärke je Player', () => {
    const el = mount({ volume: 80 })
    const input = q<HTMLInputElement>(el, '.vol')
    input.value = '30'
    input.dispatchEvent(new Event('input'))
    el.remove()
    const again = mount({ volume: 80 })
    expect((again as unknown as { audio: HTMLAudioElement }).audio.volume).toBe(0.3)
  })

  it('media session', () => {
    const setActionHandler = vi.fn()
    vi.stubGlobal('MediaMetadata', class { init: MediaMetadataInit; constructor(init: MediaMetadataInit) { this.init = init } })
    Object.defineProperty(navigator, 'mediaSession', { value: { metadata: null, playbackState: 'none', setActionHandler }, configurable: true })
    const el = mount()
    el.nowPlaying = playing
    const metadata = (navigator.mediaSession.metadata as unknown as { init: MediaMetadataInit }).init
    expect(metadata.title).toBe('Dreams')
    expect(metadata.artist).toBe('Fleetwood Mac')
    expect(metadata.album).toBe('Visador Radio')
    expect(metadata.artwork?.[0]?.src).toBe('https://img.example/dreams.jpg')
    expect(setActionHandler).toHaveBeenCalledWith('pause', expect.any(Function))
  })
})

describe('Player: Laden und Pegel', () => {
  it('missing player shows link', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ error: { code: 'player_not_found' } }), { status: 404 })))
    RadioPlayer.base = 'https://visador.out.radio.test'
    const el = document.createElement('radio-player') as RadioPlayer
    el.dataset.player = 'weg'
    document.body.append(el)
    await vi.waitFor(() => expect(el.shadowRoot!.querySelector('a')).not.toBeNull())
    const link = el.shadowRoot!.querySelector('a')!
    expect(link.textContent).toBe('Radio hören')
    expect(link.href).toBe('https://visador.out.radio.test/')
  })

  it('lädt die Einstellungen von der Adresse der Player-Datei', async () => {
    const calls: string[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string) => {
      calls.push(url)
      return new Response(JSON.stringify(url.includes('/player/') ? config() : playing), { status: 200 })
    }))
    RadioPlayer.base = 'https://visador.out.radio.test'
    const el = document.createElement('radio-player') as RadioPlayer
    el.dataset.player = 'abc'
    document.body.append(el)
    await vi.waitFor(() => expect(q<HTMLElement>(el, '.title').textContent).toBe('Dreams'))
    expect(calls[0]).toBe('https://visador.out.radio.test/player/abc.json')
    expect(calls[1]).toContain('/now-playing.json?player=')
  })

  it('switches meter to server levels', async () => {
    vi.useFakeTimers()
    const frames: FrameRequestCallback[] = []
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => { frames.push(cb); return frames.length })
    vi.stubGlobal('cancelAnimationFrame', () => undefined)
    const analyser = { fftSize: 0, smoothingTimeConstant: 0, frequencyBinCount: 8, connect: vi.fn(), getByteFrequencyData: (a: Uint8Array) => a.fill(0) }
    class FakeContext {
      destination = {}
      createMediaElementSource() { return { connect: vi.fn() } }
      createAnalyser() { return analyser }
      resume() { return Promise.resolve() }
      close() { return Promise.resolve() }
    }
    vi.stubGlobal('AudioContext', FakeContext)
    vi.spyOn(Meter, 'browserCanAnalyse').mockReturnValue(true)
    const fetchMock = vi.fn(async () => new Response(JSON.stringify({ peak: -6, momentary: -14, at: '' }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const fallback = vi.fn()
    const meter = new Meter(document.createElement('canvas'), 'level', 1500, 'https://s.test/now-playing/levels.json', 500, fallback, () => '#fff', false)
    meter.attach(new Audio())
    meter.start()
    const now = performance.now()
    frames.shift()?.(now + 100)
    expect(meter.usesServer).toBe(false)
    frames.shift()?.(now + 1700)
    expect(meter.usesServer).toBe(true)
    expect(fallback).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(10)
    expect(fetchMock).toHaveBeenCalledWith('https://s.test/now-playing/levels.json', expect.anything())

    // Im verdeckten Tab sieht niemand die Anzeige: Dann fragt der Player den Server nicht (jede Abfrage kostet dort Rechenzeit).
    const before = fetchMock.mock.calls.length
    const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
    await vi.advanceTimersByTimeAsync(2_000)
    expect(fetchMock.mock.calls.length).toBe(before)
    visibility.mockReturnValue('visible')
    await vi.advanceTimersByTimeAsync(600)
    expect(fetchMock.mock.calls.length).toBeGreaterThan(before)
    visibility.mockRestore()
  })

  it('spielt nach einem Abbruch ohne Klanganalyse weiter', () => {
    const fallback = vi.fn()
    vi.stubGlobal('AudioContext', class { destination = {}; createMediaElementSource() { return { connect() {} } } createAnalyser() { return { frequencyBinCount: 8, connect() {} } } close() { return Promise.resolve() } })
    vi.spyOn(Meter, 'browserCanAnalyse').mockReturnValue(true)
    const meter = new Meter(document.createElement('canvas'), 'level', 1500, 'https://s.test/l', 500, fallback, () => '#fff', false)
    meter.attach(new Audio())
    meter.fallBackToServer()
    meter.fallBackToServer()
    expect(meter.usesServer).toBe(true)
    expect(fallback).toHaveBeenCalledOnce()
  })

  it('misst auf iOS gar nicht erst im Browser', () => {
    vi.stubGlobal('AudioContext', class {})
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)')
    expect(Meter.browserCanAnalyse()).toBe(false)
  })

  it('übergeht Antworten in fremdem Aufbau', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"error":"wartung"}', { status: 200 })))
    const el = mount()
    el.nowPlaying = playing
    await vi.waitFor(() => expect((fetch as unknown as { mock: { calls: unknown[] } }).mock.calls.length).toBeGreaterThan(0))
    await Promise.resolve()
    expect(q<HTMLElement>(el, '.title').textContent).toBe('Dreams')
    expect(isNowPlaying({ station: { name: 'X' }, track: null, history: [] })).toBe(true)
    expect(isNowPlaying({ station: { name: 'X' }, track: { artist: null }, history: [] })).toBe(false)
  })

  it('öffnet beim Knopf das Popup-Fenster', () => {
    const open = vi.fn(() => ({}) as Window)
    vi.stubGlobal('open', open)
    const el = mount({ form: 'button' })
    q<HTMLButtonElement>(el, '.play').click()
    expect(open).toHaveBeenCalledWith(`${config().popup_url}?site=${location.hostname}`, `radio-player-${config().id}`, 'popup,width=400,height=720')
  })
})

describe('Player: Webseite für die Statistik (#179)', () => {
  const start = (el: RadioPlayer): URL => {
    let started = ''
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(function (this: HTMLMediaElement) { started = this.src; return Promise.resolve() })
    q<HTMLButtonElement>(el, '.play').click()
    return new URL(started)
  }
  afterEach(() => history.replaceState(null, '', '/'))

  it('nennt beim Start die Webseite, auf der er eingebaut ist', () => {
    const url = start(mount({ form: 'card' }))
    expect(url.searchParams.get('site')).toBe(location.hostname)
    expect(url.searchParams.get('src')).toBe(new URL(config().streams['aac-high']!.url).searchParams.get('src'))
  })

  it('gibt im eigenen Fenster die Webseite weiter, die es geöffnet hat', () => {
    history.replaceState(null, '', '/player/1?site=zeitung.test')
    expect(start(mount({}, 'popup')).searchParams.get('site')).toBe('zeitung.test')
  })

  it('nennt im direkt geöffneten Fenster keine Webseite', () => {
    history.replaceState(null, '', '/player/1')
    expect(start(mount({}, 'popup')).searchParams.has('site')).toBe(false)
  })
})

describe('Player: Sendung (#180)', () => {
  const breakfast = { name: 'Frühstück mit Anna', start: '2026-12-19T06:00:00+01:00', end: '2026-12-19T10:00:00+01:00' }
  const morning = { name: 'Vormittag', start: '2026-12-19T10:00:00+01:00', end: '2026-12-19T12:00:00+01:00' }
  const text = (el: RadioPlayer, selector: string) => q<HTMLElement>(el, selector).textContent
  const at = (iso: string) => new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })

  it('wechselt die Sendung mit der nächsten Abfrage, ohne neu zu laden', async () => {
    vi.useFakeTimers()
    let show = breakfast
    const fetched = vi.fn(async () => new Response(JSON.stringify({ ...playing, show, next_show: morning }), { status: 200 }))
    vi.stubGlobal('fetch', fetched)
    const el = mount({ form: 'card' })
    await vi.advanceTimersByTimeAsync(0)
    const line = q<HTMLElement>(el, '.show')
    expect(line.textContent).toBe(`Frühstück mit Anna, bis ${at(breakfast.end)} Uhr`)
    q<HTMLButtonElement>(el, '.play').click()
    const state = el.state
    show = morning
    await vi.advanceTimersByTimeAsync(config().timing.poll_seconds * 1000)
    expect(q<HTMLElement>(el, '.show')).toBe(line)
    expect(line.textContent).toBe(`Vormittag, bis ${at(morning.end)} Uhr`)
    expect(el.state).toBe(state)
    expect(fetched.mock.calls.filter((call) => /\/player[/.]/.test(String((call as unknown[])[0]))), 'Player-Datei und Einstellungen lädt er nicht noch einmal').toEqual([])
  })

  it('nennt sie in Karte und Fenster in eigener Zeile, in Kapsel und Leiste neben „Live“', () => {
    for (const form of ['card', 'popup', 'capsule', 'bar'] as const) {
      const el = mount(form === 'popup' ? {} : { form }, form === 'popup' ? 'popup' : undefined)
      el.nowPlaying = { ...playing, show: breakfast }
      const own = form === 'card' || form === 'popup'
      expect([form, text(el, '.show') !== '', text(el, '.ey')]).toEqual([form, own, own ? 'Live · Visador Radio' : 'Live · Frühstück mit Anna'])
      el.remove()
    }
  })

  it('lässt die Stelle leer, wenn keine Sendung läuft oder der Sender sie abschaltet', () => {
    for (const [options, show] of [[{ show: false }, breakfast], [{}, null], [{}, undefined], [{}, { name: 5 }]] as const) {
      const el = mount({ form: 'capsule', ...options })
      el.nowPlaying = { ...playing, show: show as typeof breakfast }
      expect(text(el, '.show')).toBe('')
      expect(text(el, '.ey')).toBe('Live · Visador Radio')
      el.remove()
    }
  })

  it('setzt den Namen als Text, nie als HTML', () => {
    const el = mount({ form: 'card' })
    el.nowPlaying = { ...playing, show: { ...breakfast, name: '<img src=x>' } }
    expect(q<HTMLElement>(el, '.show').querySelector('img')).toBeNull()
    expect(text(el, '.show')).toContain('<img src=x>')
  })
})
