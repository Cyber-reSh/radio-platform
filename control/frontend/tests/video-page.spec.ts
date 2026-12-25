import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DEFAULT_RETRY_SECONDS, LOAD_ERROR_TEXT, OFFLINE_TEXT, UNSUPPORTED_TEXT, readConfig, startVideoPage } from '../src/player/video-page'
import type { VideoPageDeps } from '../src/player/video-page'
import type { HlsErrorData, HlsLike, HlsStatic } from '../src/player/hls'

const SOURCE = 'https://visador.out.radio.test/video/live.m3u8?src=web'

class FakeHls implements HlsLike {
  static instances: FakeHls[] = []
  static supported = true
  static isSupported(): boolean { return FakeHls.supported }
  source: string | null = null
  media: HTMLMediaElement | null = null
  recovered = 0
  destroyed = false
  private listeners: Record<string, Array<(event: string, data: HlsErrorData) => void>> = {}
  readonly config: Record<string, unknown>
  constructor(config: Record<string, unknown> = {}) { this.config = config; FakeHls.instances.push(this) }
  loadSource(url: string): void { this.source = url }
  attachMedia(media: HTMLMediaElement): void { this.media = media }
  startLoad(): void {}
  recoverMediaError(): void { this.recovered++ }
  destroy(): void { this.destroyed = true }
  on(event: string, listener: (event: string, data: HlsErrorData) => void): void { (this.listeners[event] ??= []).push(listener) }
  emit(event: string, data: HlsErrorData = {}): void { for (const l of this.listeners[event] ?? []) l(event, data) }
}

function stage(retry = '20'): HTMLElement {
  document.body.innerHTML = `<main id="stage" data-source="${SOURCE}" data-hls-script="https://visador.out.radio.test/player/hls-1.0.0.js" data-hls-integrity="sha384-abc" data-retry-seconds="${retry}"><video></video><p role="status" hidden></p></main>`
  return document.getElementById('stage') as HTMLElement
}

/** Nachgestellte Umgebung: Antworten der Hauptliste der Reihe nach, Pausen laufen erst auf Zuruf ab. */
function environment(answers: Array<number | 'network'>): { deps: VideoPageDeps; fetched: string[]; waits: number[]; elapse: () => Promise<void>; library: ReturnType<typeof vi.fn> } {
  const fetched: string[] = []
  const waits: number[] = []
  let pending: (() => void) | null = null
  const library = vi.fn(async () => FakeHls as unknown as HlsStatic)
  const deps: VideoPageDeps = {
    fetch: async (url) => {
      fetched.push(url)
      const answer = answers.shift() ?? 404
      if (answer === 'network') throw new TypeError('offline')
      return { ok: answer === 200, status: answer }
    },
    library,
    later: (run, seconds) => { waits.push(seconds); pending = run; return waits.length },
    cancel: () => {},
  }
  const elapse = async (): Promise<void> => { const run = pending; pending = null; run?.(); await settle() }
  return { deps, fetched, waits, elapse, library }
}

async function settle(): Promise<void> {
  for (let i = 0; i < 8; i++) await Promise.resolve()
}

let canPlay = ''
beforeEach(() => {
  FakeHls.instances = []
  FakeHls.supported = true
  canPlay = ''
  vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockImplementation(() => canPlay as CanPlayTypeResult)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(async () => {})
})
afterEach(() => { vi.restoreAllMocks(); document.body.innerHTML = '' })

describe('Seite mit dem Bild eines Senders', () => {
  it('liest ihre Angaben und fällt bei einer unbrauchbaren Pause auf die Vorgabe zurück', () => {
    expect(readConfig(stage('40'))).toEqual({ source: SOURCE, hlsScript: 'https://visador.out.radio.test/player/hls-1.0.0.js', hlsIntegrity: 'sha384-abc', retrySeconds: 40 })
    for (const bad of ['', '4', '301', 'bald', '7.5']) expect(readConfig(stage(bad))?.retrySeconds).toBe(DEFAULT_RETRY_SECONDS)
    const empty = document.createElement('main')
    expect(readConfig(empty)).toBeNull()
  })

  it('sagt, dass der Sender nicht überträgt, und fragt nach der Pause wieder nach', async () => {
    const env = environment([404, 404, 200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const status = el.querySelector('[role="status"]') as HTMLElement
    const video = el.querySelector('video') as HTMLVideoElement
    expect(status.textContent).toBe(OFFLINE_TEXT)
    expect(status.hidden).toBe(false)
    expect(video.hidden).toBe(true)
    expect(env.waits).toEqual([20])
    expect(FakeHls.instances).toHaveLength(0)

    await env.elapse()
    expect(env.fetched).toEqual([SOURCE, SOURCE])
    expect(env.waits).toEqual([20, 20])

    // Jetzt überträgt der Sender: Das Bild startet über hls.js, der Hinweis verschwindet.
    await env.elapse()
    expect(status.hidden).toBe(true)
    expect(video.hidden).toBe(false)
    expect(FakeHls.instances).toHaveLength(1)
    expect(FakeHls.instances[0].source).toBe(SOURCE)
    expect(FakeHls.instances[0].media).toBe(video)
    expect(env.waits).toHaveLength(2)
  })

  it('spielt in Browsern mit eigenem HLS ohne hls.js', async () => {
    canPlay = 'maybe'
    const env = environment([200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    expect((el.querySelector('video') as HTMLVideoElement).getAttribute('src')).toBe(SOURCE)
    expect(env.library).not.toHaveBeenCalled()
    expect(FakeHls.instances).toHaveLength(0)
  })

  it('behebt Fehler im Bild im laufenden Betrieb und fragt bei einem Abbruch neu nach', async () => {
    const env = environment([200, 404])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const hls = FakeHls.instances[0]
    // Ohne Metadaten-Spur: hls.js lädt für sie eine data:-Adresse, die die Seite nicht freigibt. Der Worker bleibt an;
    // ihn erlaubt die Seite selbst (worker-src blob:).
    expect(hls.config).toEqual({ enableID3MetadataCues: false, enableEmsgMetadataCues: false, enableDateRangeMetadataCues: false })
    hls.emit('hlsError', { fatal: false, type: 'networkError' })
    expect(env.fetched).toHaveLength(1)
    hls.emit('hlsError', { fatal: true, type: 'mediaError' })
    expect(hls.recovered).toBe(1)
    expect(hls.destroyed).toBe(false)

    // Die Übertragung endet: Die Liste ist weg, die Seite sagt es und wartet.
    hls.emit('hlsError', { fatal: true, type: 'networkError', details: 'levelLoadError' })
    await settle()
    expect(hls.destroyed).toBe(true)
    expect(env.fetched).toHaveLength(2)
    expect((el.querySelector('[role="status"]') as HTMLElement).textContent).toBe(OFFLINE_TEXT)
    expect(env.waits).toEqual([20])
  })

  it('unterscheidet eine Störung der Verbindung von einem Sender ohne Bild', async () => {
    const env = environment(['network', 503])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const status = el.querySelector('[role="status"]') as HTMLElement
    expect(status.textContent).toBe(LOAD_ERROR_TEXT)
    await env.elapse()
    expect(status.textContent).toBe(LOAD_ERROR_TEXT)
    expect(env.waits).toEqual([20, 20])
  })

  it('sagt es, wenn der Browser das Bild nicht abspielen kann, und wenn hls.js nicht lädt', async () => {
    FakeHls.supported = false
    const env = environment([200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const status = el.querySelector('[role="status"]') as HTMLElement
    expect(status.textContent).toBe(UNSUPPORTED_TEXT)
    expect(env.waits).toEqual([])

    const broken = environment([200])
    broken.library.mockRejectedValueOnce(new Error('hls'))
    const second = stage()
    startVideoPage(second, broken.deps)
    await settle()
    expect((second.querySelector('[role="status"]') as HTMLElement).textContent).toBe(LOAD_ERROR_TEXT)
    expect(broken.waits).toEqual([20])
  })

  it('hört nach dem Anhalten auf nachzufragen', async () => {
    const env = environment([404, 200])
    const el = stage()
    const stop = startVideoPage(el, env.deps)
    await settle()
    stop()
    await env.elapse()
    expect(env.fetched).toHaveLength(1)
    expect(FakeHls.instances).toHaveLength(0)
  })
})
