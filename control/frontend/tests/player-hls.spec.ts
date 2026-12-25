import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { StreamPlayer } from '../src/player/audio'
import { RadioPlayer } from '../src/player/element'
import { loadHlsLibrary } from '../src/player/hls'
import type { HlsErrorData, HlsLike, HlsStatic } from '../src/player/hls'
import type { HlsInfo } from '../src/player/types'
import { config, playing } from './player/fixtures'

const NATIVE = 'application/vnd.apple.mpegurl'
const HLS: HlsInfo = {
  url: 'https://visador.out.radio.test/hls/live.m3u8?src=hlsports&player=0190a0b0-0000-7000-8000-000000000001',
  script_url: 'https://visador.out.radio.test/player/hls-0.9.0.js',
  script_integrity: 'sha384-abc',
  max_errors: 5,
}
const AAC = { url: 'https://visador.out.radio.test/aac-high?src=hlsports', type: 'audio/aac' }
const MP3 = { url: 'https://visador.out.radio.test/mp3?src=hlsports', type: 'audio/mpeg' }

/** Nachgestelltes hls.js: merkt sich, was der Player aufruft, und lässt Tests Ereignisse auslösen. */
class FakeHls implements HlsLike {
  static instances: FakeHls[] = []
  static supported = true
  static isSupported(): boolean { return FakeHls.supported }
  source: string | null = null
  media: HTMLMediaElement | null = null
  reloads: number[] = []
  recovered = 0
  destroyed = false
  private listeners: Record<string, Array<(event: string, data: HlsErrorData) => void>> = {}
  config: Record<string, unknown>
  constructor(config: Record<string, unknown> = {}) { this.config = config; FakeHls.instances.push(this) }
  loadSource(url: string): void { this.source = url }
  attachMedia(media: HTMLMediaElement): void { this.media = media }
  startLoad(position = -1): void { this.reloads.push(position) }
  recoverMediaError(): void { this.recovered++ }
  destroy(): void { this.destroyed = true }
  on(event: string, listener: (event: string, data: HlsErrorData) => void): void { (this.listeners[event] ??= []).push(listener) }
  emit(event: string, data: HlsErrorData = {}): void { for (const l of this.listeners[event] ?? []) l(event, data) }
}

let canPlay: Record<string, string>
const library = vi.fn(async () => FakeHls as unknown as HlsStatic)

beforeAll(() => {
  if (!customElements.get('radio-player')) customElements.define('radio-player', RadioPlayer)
})

beforeEach(() => {
  canPlay = { 'audio/aac': 'maybe', 'audio/mpeg': 'probably' }
  FakeHls.instances = []
  FakeHls.supported = true
  library.mockClear()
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
  document.head.querySelectorAll('script').forEach((s) => s.remove())
  delete window.RadioPlayerHls
})

function player(audio: HTMLAudioElement, states: string[] = [], hls: HlsInfo | null = HLS): StreamPlayer {
  return new StreamPlayer(audio, AAC, MP3, [1, 2], (s) => states.push(s), 0, hls, library)
}

describe('HLS im Player', () => {
  it('spielt HLS im Browser selbst und lädt hls.js dafür nicht', async () => {
    canPlay[NATIVE] = 'maybe'
    const audio = new Audio()
    const p = player(audio)
    await p.start()
    expect(audio.src).toBe(HLS.url)
    expect(library).not.toHaveBeenCalled()
    expect(FakeHls.instances).toHaveLength(0)
    audio.dispatchEvent(new Event('playing'))
    expect(p.state).toBe('playing')
  })

  it('lädt hls.js nur, wenn der Browser HLS nicht selbst kann', async () => {
    const audio = new Audio()
    const p = player(audio)
    await p.start()
    expect(library).toHaveBeenCalledTimes(1)
    expect(library).toHaveBeenCalledWith(HLS)
    const engine = FakeHls.instances[0]!
    expect(engine.source).toBe(HLS.url)
    expect(engine.media).toBe(audio)
    expect(engine.config.enableWorker).toBe(false)
    // Ohne Metadaten-Spur: hls.js lädt für sie eine data:-Adresse, die strenge Seiten sperren. Der Titel kommt aus now-playing.json.
    expect(engine.config).toMatchObject({ enableID3MetadataCues: false, enableEmsgMetadataCues: false, enableDateRangeMetadataCues: false })
    expect(audio.getAttribute('src')).toBeNull()
    expect(HTMLMediaElement.prototype.play).toHaveBeenCalledTimes(1)

    // Ohne HLS beim Player bleibt alles beim Icecast-Stream.
    const plain = new Audio()
    await player(plain, [], null).start()
    expect(plain.src).toBe(AAC.url)
    expect(library).toHaveBeenCalledTimes(1)
  })

  it('fällt bei 404 der Hauptliste sofort auf den Icecast-Stream zurück', async () => {
    const audio = new Audio()
    const states: string[] = []
    const p = player(audio, states)
    await p.start()
    const engine = FakeHls.instances[0]!
    engine.emit('hlsError', { fatal: true, type: 'networkError', details: 'manifestLoadError', response: { code: 404 } })
    await Promise.resolve()
    expect(engine.destroyed).toBe(true)
    expect(p.usesHls()).toBe(false)
    expect(audio.src).toBe(AAC.url)
    expect(states).not.toContain('failed')
    audio.dispatchEvent(new Event('playing'))
    expect(p.state).toBe('playing')
  })

  it('fällt im Browser mit eigenem HLS zurück, wenn vor dem ersten Ton ein Fehler kommt', async () => {
    canPlay[NATIVE] = 'maybe'
    const audio = new Audio()
    const p = player(audio)
    await p.start()
    audio.dispatchEvent(new Event('error'))
    await Promise.resolve()
    expect(p.usesHls()).toBe(false)
    expect(audio.src).toBe(AAC.url)
  })

  it('fällt nach fünf Fehlern in Folge zurück, vorher lädt es neu', async () => {
    const audio = new Audio()
    const states: string[] = []
    const p = player(audio, states)
    await p.start()
    const engine = FakeHls.instances[0]!
    const error = { fatal: true, type: 'networkError', details: 'levelLoadError' }
    for (let i = 1; i <= 4; i++) {
      engine.emit('hlsError', error)
      expect(engine.reloads).toHaveLength(i)
      expect(p.usesHls()).toBe(true)
    }
    // Ein angekommenes Segment zählt die Fehler wieder von vorn.
    engine.emit('hlsFragLoaded')
    for (let i = 5; i <= 8; i++) engine.emit('hlsError', error)
    expect(p.usesHls()).toBe(true)
    expect(engine.destroyed).toBe(false)
    engine.emit('hlsError', error)
    await Promise.resolve()
    expect(engine.destroyed).toBe(true)
    expect(p.usesHls()).toBe(false)
    expect(audio.src).toBe(AAC.url)
    expect(states).not.toContain('failed')
  })

  it('nimmt die Grenze aus den Einstellungen', async () => {
    const audio = new Audio()
    const p = player(audio, [], { ...HLS, max_errors: 2 })
    await p.start()
    const engine = FakeHls.instances[0]!
    engine.emit('hlsError', { fatal: true, type: 'networkError', details: 'levelLoadError' })
    expect(p.usesHls()).toBe(true)
    engine.emit('hlsError', { fatal: true, type: 'networkError', details: 'levelLoadError' })
    expect(p.usesHls()).toBe(false)
  })

  it('holt bei abgelaufenem Segmentlink eine neue Liste und spielt weiter', async () => {
    const audio = new Audio()
    const states: string[] = []
    const p = player(audio, states)
    await p.start()
    audio.dispatchEvent(new Event('playing'))
    const engine = FakeHls.instances[0]!
    engine.emit('hlsError', { fatal: false, type: 'networkError', details: 'fragLoadError', response: { code: 403 } })
    expect(engine.reloads).toEqual([-1])
    expect(engine.destroyed).toBe(false)
    expect(p.usesHls()).toBe(true)
    expect(p.state).toBe('playing')
    expect(FakeHls.instances).toHaveLength(1)
    // Andere Fehler, die hls.js selbst behebt, lösen nichts aus.
    engine.emit('hlsError', { fatal: false, type: 'networkError', details: 'fragLoadError', response: { code: 502 } })
    engine.emit('hlsError', { fatal: false, type: 'mediaError', details: 'bufferStalledError' })
    expect(engine.reloads).toEqual([-1])
    // Ein Fehler beim Dekodieren wird an Ort und Stelle behoben.
    engine.emit('hlsError', { fatal: true, type: 'mediaError', details: 'bufferAppendError' })
    expect(engine.recovered).toBe(1)
    expect(states).not.toContain('failed')
  })

  it('spielt den Icecast-Stream, wenn hls.js nicht ankommt oder der Browser es nicht trägt', async () => {
    const audio = new Audio()
    const p = new StreamPlayer(audio, AAC, MP3, [1], () => undefined, 0, HLS, async () => { throw new Error('gesperrt') })
    await p.start()
    await Promise.resolve()
    expect(p.usesHls()).toBe(false)
    expect(audio.src).toBe(AAC.url)

    FakeHls.supported = false
    const other = new Audio()
    const q = player(other)
    await q.start()
    await Promise.resolve()
    expect(FakeHls.instances).toHaveLength(0)
    expect(other.src).toBe(AAC.url)
  })

  it('räumt beim Stoppen auf und versucht HLS beim nächsten Start wieder', async () => {
    const audio = new Audio()
    const p = player(audio)
    await p.start()
    const engine = FakeHls.instances[0]!
    engine.emit('hlsError', { fatal: true, type: 'networkError', details: 'manifestLoadError' })
    await Promise.resolve()
    expect(p.usesHls()).toBe(false)
    p.stop()
    expect(p.state).toBe('idle')
    p.toggle()
    await vi.waitFor(() => expect(FakeHls.instances).toHaveLength(2))
    expect(p.usesHls()).toBe(true)
    p.stop()
    expect(FakeHls.instances[1]!.destroyed).toBe(true)
  })

  it('lädt das Stück mit hls.js einmal, mit Prüfwert', async () => {
    const first = loadHlsLibrary(HLS)
    const second = loadHlsLibrary(HLS)
    const scripts = document.head.querySelectorAll<HTMLScriptElement>('script')
    expect(scripts).toHaveLength(1)
    expect(scripts[0]!.src).toBe(HLS.script_url)
    expect(scripts[0]!.integrity).toBe('sha384-abc')
    expect(scripts[0]!.crossOrigin).toBe('anonymous')
    window.RadioPlayerHls = FakeHls as unknown as HlsStatic
    scripts[0]!.dispatchEvent(new Event('load'))
    expect(await first).toBe(FakeHls)
    expect(await second).toBe(FakeHls)
    // Danach kommt die Klasse ohne weiteres Skript.
    expect(await loadHlsLibrary(HLS)).toBe(FakeHls)
    expect(document.head.querySelectorAll('script')).toHaveLength(1)
  })

  it('meldet ein Stück, das nicht lädt, und versucht es beim nächsten Mal neu', async () => {
    const failed = loadHlsLibrary(HLS)
    document.head.querySelector('script')!.dispatchEvent(new Event('error'))
    await expect(failed).rejects.toThrow()
    document.head.querySelectorAll('script').forEach((s) => s.remove())
    void loadHlsLibrary(HLS).catch(() => undefined)
    expect(document.head.querySelectorAll('script')).toHaveLength(1)
  })

  it('nimmt HLS nur, wenn Player und Sender es anbieten, und zeigt den Titel weiter aus now-playing.json', async () => {
    window.RadioPlayerHls = FakeHls as unknown as HlsStatic
    RadioPlayer.base = 'https://visador.out.radio.test'
    const calls: string[] = []
    const mount = async (options: Record<string, unknown>, hls: HlsInfo | null): Promise<RadioPlayer> => {
      vi.stubGlobal('fetch', vi.fn(async (url: string) => {
        calls.push(url)
        return new Response(JSON.stringify(url.includes('/player/') ? { ...config({ form: 'card', ...options }), hls } : playing), { status: 200 })
      }))
      vi.mocked(HTMLMediaElement.prototype.play).mockClear()
      const el = document.createElement('radio-player') as RadioPlayer
      el.dataset.player = 'abc'
      document.body.append(el)
      await vi.waitFor(() => expect(el.shadowRoot!.querySelector('.title')?.textContent).toBe('Dreams'))
      el.shadowRoot!.querySelector<HTMLButtonElement>('.play')!.click()
      await vi.waitFor(() => expect(HTMLMediaElement.prototype.play).toHaveBeenCalled())
      return el
    }
    await mount({ hls: true }, HLS)
    expect(FakeHls.instances).toHaveLength(1)
    // Die Seite, auf der der Player steht, reist wie beim Icecast-Stream mit.
    expect(FakeHls.instances[0]!.source).toBe(`${HLS.url}&site=localhost`)
    expect(calls.some((url) => url.includes('/now-playing.json?player='))).toBe(true)

    // Player ohne die Option, oder Sender ohne HLS: Icecast.
    FakeHls.instances = []
    await mount({ hls: false }, HLS)
    await mount({ hls: true }, null)
    expect(FakeHls.instances).toHaveLength(0)
  })
})
