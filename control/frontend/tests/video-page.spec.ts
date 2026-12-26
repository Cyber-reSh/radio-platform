import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DEFAULT_NATIVE_VENDORS, DEFAULT_RETRY_SECONDS, LOAD_ERROR_TEXT, OFFLINE_TEXT, RESTART_TEXT, UNSUPPORTED_TEXT, readConfig, startVideoPage } from '../src/player/video-page'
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

function stage(retry = '20', vendors: string | null = 'Apple'): HTMLElement {
  const native = vendors === null ? '' : ` data-native-vendors="${vendors}"`
  document.body.innerHTML = `<main id="stage" data-source="${SOURCE}" data-hls-script="https://visador.out.radio.test/player/hls-1.0.0.js" data-hls-integrity="sha384-abc" data-retry-seconds="${retry}"${native}><video></video><p role="status" hidden></p></main>`
  return document.getElementById('stage') as HTMLElement
}

/** Nachgestellte Umgebung: Antworten der Hauptliste der Reihe nach, Pausen laufen erst auf Zuruf ab. */
function environment(answers: Array<number | 'network'>): { deps: VideoPageDeps; fetched: string[]; waits: number[]; checks: number[]; elapse: () => Promise<void>; tick: () => Promise<void>; library: ReturnType<typeof vi.fn> } {
  const fetched: string[] = []
  const waits: number[] = []
  const checks: number[] = []
  let pending: (() => void) | null = null
  let check: { handle: number; run: () => void } | null = null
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
    every: (run, seconds) => { checks.push(seconds); check = { handle: checks.length, run }; return checks.length },
    cancelEvery: (handle) => { if (check?.handle === handle) check = null },
    vendor: () => vendor,
  }
  const tick = async (): Promise<void> => { check?.run(); await settle() }
  const elapse = async (): Promise<void> => { const run = pending; pending = null; run?.(); await settle() }
  return { deps, fetched, waits, checks, elapse, tick, library }
}

/** Stellt nach, wie weit das Bild gelaufen ist und ob jemand es angehalten hat. */
function playback(video: HTMLVideoElement, state: { time: number; paused?: boolean; ended?: boolean }): void {
  Object.defineProperty(video, 'currentTime', { configurable: true, get: () => state.time })
  Object.defineProperty(video, 'paused', { configurable: true, get: () => state.paused ?? false })
  Object.defineProperty(video, 'ended', { configurable: true, get: () => state.ended ?? false })
}

async function settle(): Promise<void> {
  for (let i = 0; i < 8; i++) await Promise.resolve()
}

let canPlay = ''
/** Herstellerangabe des Browsers: Chrome nennt Google, Safari und alle Browser auf dem iPhone nennen Apple. */
let vendor = 'Google Inc.'
/** Je Aufruf von load(): Stand der Adresse am Videoelement in diesem Augenblick. */
let loads: Array<string | null> = []
beforeEach(() => {
  FakeHls.instances = []
  FakeHls.supported = true
  canPlay = ''
  vendor = 'Google Inc.'
  loads = []
  vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(function (this: HTMLMediaElement) { loads.push(this.getAttribute('src')) })
  vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockImplementation(() => canPlay as CanPlayTypeResult)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(async () => {})
})
afterEach(() => { vi.restoreAllMocks(); document.body.innerHTML = '' })

describe('Seite mit dem Bild eines Senders', () => {
  it('liest ihre Angaben und fällt bei einer unbrauchbaren Pause auf die Vorgabe zurück', () => {
    expect(readConfig(stage('40'))).toEqual({ source: SOURCE, hlsScript: 'https://visador.out.radio.test/player/hls-1.0.0.js', hlsIntegrity: 'sha384-abc', retrySeconds: 40, nativeVendors: ['Apple'] })
    expect(readConfig(stage('20', 'Apple|Samsung'))?.nativeVendors).toEqual(['Apple', 'Samsung'])
    expect(readConfig(stage('20', ''))?.nativeVendors).toEqual([])
    expect(readConfig(stage('20', null))?.nativeVendors).toEqual(DEFAULT_NATIVE_VENDORS)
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
    vendor = 'Apple Computer, Inc.'
    const env = environment([200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    expect((el.querySelector('video') as HTMLVideoElement).getAttribute('src')).toBe(SOURCE)
    expect(env.library).not.toHaveBeenCalled()
    expect(FakeHls.instances).toHaveLength(0)
  })

  it('nutzt hls.js, wenn der Browser es kann, auch wenn er HLS selbst abspielt', async () => {
    // Chrome spielt HLS seit Version 142 selbst, meldet aber das Ende einer Übertragung nicht und bricht bei einer
    // frischen Liste mit zwei Segmenten ab. Nur die genannten Hersteller spielen mit ihrem eigenen HLS.
    canPlay = 'maybe'
    const env = environment([200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    expect(FakeHls.instances).toHaveLength(1)
    expect(FakeHls.instances[0].media).toBe(video)
    expect(video.hasAttribute('src')).toBe(false)

    // Die Liste der Hersteller kommt von der Seite: Steht Google darin, spielt Chrome selbst.
    const listed = environment([200])
    const second = stage('20', 'Apple|Google')
    startVideoPage(second, listed.deps)
    await settle()
    expect((second.querySelector('video') as HTMLVideoElement).getAttribute('src')).toBe(SOURCE)
    expect(listed.library).not.toHaveBeenCalled()
    expect(FakeHls.instances).toHaveLength(1)

    // Eine leere Liste lässt auch Safari hls.js nutzen.
    vendor = 'Apple Computer, Inc.'
    const none = environment([200])
    const third = stage('20', '')
    startVideoPage(third, none.deps)
    await settle()
    expect(FakeHls.instances).toHaveLength(2)
  })

  it('spielt mit dem HLS des Browsers, wenn hls.js dort nicht läuft oder nicht lädt', async () => {
    canPlay = 'maybe'
    FakeHls.supported = false
    const env = environment([200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    expect((el.querySelector('video') as HTMLVideoElement).getAttribute('src')).toBe(SOURCE)
    expect((el.querySelector('[role="status"]') as HTMLElement).hidden).toBe(true)
    expect(FakeHls.instances).toHaveLength(0)

    const broken = environment([200])
    broken.library.mockRejectedValueOnce(new Error('hls'))
    const second = stage()
    startVideoPage(second, broken.deps)
    await settle()
    expect((second.querySelector('video') as HTMLVideoElement).getAttribute('src')).toBe(SOURCE)
    expect(broken.waits).toEqual([])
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
    // Die Herstellerangabe allein reicht nicht: Ohne eigenes HLS im Browser bleibt nur hls.js.
    vendor = 'Apple Computer, Inc.'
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

  it('fragt neu nach, wenn das Bild stehen bleibt, und sagt dann, dass der Sender nicht überträgt', async () => {
    // Browser mit eigenem HLS melden das Ende einer Übertragung nicht: Das Bild friert ein, die Liste ist weg.
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 404])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    const status = el.querySelector('[role="status"]') as HTMLElement
    const state = { time: 0 }
    playback(video, state)
    expect(env.checks).toEqual([20])

    state.time = 8
    await env.tick()
    state.time = 16
    await env.tick()
    expect(env.fetched).toHaveLength(1)
    expect(status.hidden).toBe(true)

    // Zwei Prüfungen hintereinander dieselbe Stelle: Das Bild steht.
    await env.tick()
    expect(env.fetched).toHaveLength(2)
    expect(status.textContent).toBe(OFFLINE_TEXT)
    expect(video.hasAttribute('src')).toBe(false)
    expect(env.waits).toEqual([20])

    // Die Prüfung endet mit dem Bild; erst die Nachfrage nach der Pause startet es wieder.
    await env.tick()
    expect(env.fetched).toHaveLength(2)
  })

  it('lässt ein angehaltenes und ein beendetes Bild in Ruhe', async () => {
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 200])
    const el = stage('30')
    startVideoPage(el, env.deps)
    await settle()
    const state: { time: number; paused?: boolean; ended?: boolean } = { time: 12, paused: true }
    playback(el.querySelector('video') as HTMLVideoElement, state)
    expect(env.checks).toEqual([30])
    for (let i = 0; i < 3; i++) await env.tick()
    state.paused = false
    state.ended = true
    for (let i = 0; i < 3; i++) await env.tick()
    expect(env.fetched).toHaveLength(1)
  })

  it('startet ein stehendes Bild über hls.js neu, wenn der Sender weiter überträgt', async () => {
    const env = environment([200, 200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const state = { time: 4 }
    playback(el.querySelector('video') as HTMLVideoElement, state)
    await env.tick()
    state.time = 8
    await env.tick()
    // Das Bild lief schon; jetzt steht es zwei Prüfungen lang.
    await env.tick()
    expect(FakeHls.instances).toHaveLength(2)
    expect(FakeHls.instances[0].destroyed).toBe(true)
    expect(FakeHls.instances[1].source).toBe(SOURCE)
    expect((el.querySelector('[role="status"]') as HTMLElement).hidden).toBe(true)
    expect(env.checks).toEqual([20, 20])
  })

  it('wartet die Pause ab, wenn das Bild gleich nach dem Start abbricht, obwohl der Sender überträgt', async () => {
    // Gemessen mit dem HLS von Chrome: Solange die Liste einer frischen Übertragung zwei Segmente nennt, bricht das Bild
    // nach dem Wechsel der Qualität ab. Ohne Pause begann die Seite mehrmals je Sekunde von vorn.
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 200, 200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    const status = el.querySelector('[role="status"]') as HTMLElement
    video.dispatchEvent(new Event('error'))
    await settle()
    expect(env.fetched).toHaveLength(2)
    expect(video.hasAttribute('src')).toBe(false)
    expect(status.textContent).toBe(RESTART_TEXT)
    expect(status.hidden).toBe(false)
    expect(env.waits).toEqual([20])

    await env.elapse()
    expect(env.fetched).toHaveLength(3)
    expect(video.getAttribute('src')).toBe(SOURCE)
    expect(status.hidden).toBe(true)
  })

  it('sagt gleich nach einem Abbruch, dass der Sender nicht mehr überträgt', async () => {
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 404])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    video.dispatchEvent(new Event('error'))
    await settle()
    expect((el.querySelector('[role="status"]') as HTMLElement).textContent).toBe(OFFLINE_TEXT)
    expect(env.waits).toEqual([20])
  })

  it('startet ein Bild, das schon lief, nach einem Abbruch sofort neu', async () => {
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 200, 200])
    const el = stage()
    startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    const state = { time: 2 }
    playback(video, state)
    await env.tick()
    state.time = 20
    await env.tick()
    video.dispatchEvent(new Event('error'))
    await settle()
    expect(env.fetched).toHaveLength(2)
    expect(video.getAttribute('src')).toBe(SOURCE)
    expect((el.querySelector('[role="status"]') as HTMLElement).hidden).toBe(true)
    expect(env.waits).toEqual([])

    // Das neu gestartete Bild muss erst wieder weiterlaufen: Bricht es gleich ab, gilt die Pause.
    video.dispatchEvent(new Event('error'))
    await settle()
    expect(env.fetched).toHaveLength(3)
    expect((el.querySelector('[role="status"]') as HTMLElement).textContent).toBe(RESTART_TEXT)
    expect(env.waits).toEqual([20])
  })

  it('wartet die Pause auch ab, wenn hls.js gleich nach dem Start aufgibt oder das Bild nie anläuft', async () => {
    const env = environment([200, 200, 200, 200])
    const el = stage('25')
    startVideoPage(el, env.deps)
    await settle()
    const status = el.querySelector('[role="status"]') as HTMLElement
    FakeHls.instances[0].emit('hlsError', { fatal: true, type: 'networkError', details: 'levelLoadError' })
    await settle()
    expect(FakeHls.instances[0].destroyed).toBe(true)
    expect(FakeHls.instances).toHaveLength(1)
    expect(status.textContent).toBe(RESTART_TEXT)
    expect(env.waits).toEqual([25])

    // Nach der Pause startet das Bild, läuft aber nie an: Die Prüfung sieht zweimal dieselbe Stelle.
    await env.elapse()
    expect(FakeHls.instances).toHaveLength(2)
    playback(el.querySelector('video') as HTMLVideoElement, { time: 0 })
    await env.tick()
    await env.tick()
    expect(FakeHls.instances[1].destroyed).toBe(true)
    expect(FakeHls.instances).toHaveLength(2)
    expect(status.textContent).toBe(RESTART_TEXT)
    expect(env.waits).toEqual([25, 25])
  })

  it('gibt das Bild im Browser frei, damit er die Listen nicht weiter abfragt', async () => {
    // Ohne load() spielt ein Browser mit eigenem HLS die alte Adresse im Hintergrund weiter und fragt ihre Liste ab.
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const env = environment([200, 404])
    const el = stage()
    const stop = startVideoPage(el, env.deps)
    await settle()
    const video = el.querySelector('video') as HTMLVideoElement
    expect(loads).toEqual([])
    video.dispatchEvent(new Event('error'))
    await settle()
    expect(video.hasAttribute('src')).toBe(false)
    expect(loads).toEqual([null])
    stop()
    expect(loads).toEqual([null])

    // Läuft das Bild beim Anhalten noch, gibt die Seite es ebenfalls frei. Mit hls.js räumt hls.js selbst auf.
    const playing = environment([200])
    const second = stage()
    const stopPlaying = startVideoPage(second, playing.deps)
    await settle()
    stopPlaying()
    canPlay = ''
    const viaLibrary = environment([200])
    const third = stage()
    const stopLibrary = startVideoPage(third, viaLibrary.deps)
    await settle()
    stopLibrary()
    expect(FakeHls.instances[0].destroyed).toBe(true)
    expect(loads).toEqual([null, null])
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

    // Auch die Prüfung auf ein stehendes Bild endet mit dem Anhalten.
    canPlay = 'maybe'
    vendor = 'Apple Computer, Inc.'
    const playing = environment([200, 200])
    const second = stage()
    const stopPlaying = startVideoPage(second, playing.deps)
    await settle()
    playback(second.querySelector('video') as HTMLVideoElement, { time: 3 })
    await playing.tick()
    stopPlaying()
    await playing.tick()
    expect(playing.fetched).toHaveLength(1)
  })
})
