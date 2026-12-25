import { HLS_ERROR, HLS_FRAG_LOAD_ERROR, HLS_FRAG_LOADED, HLS_LINK_REFUSED, HLS_MANIFEST_ERRORS, HLS_MEDIA_ERROR, loadHlsLibrary, NATIVE_HLS_TYPE } from './hls'
import type { HlsErrorData, HlsLike, HlsStatic } from './hls'
import type { HlsInfo, PlaybackState, StreamInfo } from './types'

/** MediaError.MEDIA_ERR_DECODE */
const MEDIA_ERR_DECODE = 3

/**
 * Wiedergabe eines Live-Streams: wählt AAC oder den Ersatz, verbindet bei Abbruch nach den Wartezeiten neu und meldet
 * den Zustand. Nach dem letzten Versuch steht sie auf „failed“, bis jemand erneut startet.
 *
 * Mit HLS beginnt sie dort: im Browser selbst, wo er es kann, sonst mit hls.js aus einem eigenen Stück. Fehlt die
 * Hauptliste oder häufen sich Fehler, spielt sie den Icecast-Stream weiter, bis jemand erneut startet.
 */
export class StreamPlayer {
  private attempt = 0
  private timer: ReturnType<typeof setTimeout> | null = null
  private wanted = false
  private useFallback = false
  /** Sofortige Neuverbindungen nach einem Dekodierfehler, seit der Stream zuletzt lief. */
  private decodeAttempts = 0
  private decodeRetries: number
  state: PlaybackState = 'idle'

  audio: HTMLAudioElement
  private primary: StreamInfo | null
  private fallback: StreamInfo | null
  private delays: number[]
  private onState: (state: PlaybackState) => void
  private hls: HlsInfo | null
  private loadLibrary: (info: HlsInfo) => Promise<HlsStatic>
  /** HLS ist für diesen Start aufgegeben, es läuft der Icecast-Stream. */
  private hlsOff = false
  /** Fehler in Folge, seit zuletzt ein Segment ankam oder Ton lief. */
  private hlsErrors = 0
  /** Seit dem Start lief über HLS schon Ton. */
  private hlsPlayed = false
  private engine: HlsLike | null = null

  constructor(audio: HTMLAudioElement, primary: StreamInfo | null, fallback: StreamInfo | null, delays: number[], onState: (state: PlaybackState) => void, decodeRetries = 0, hls: HlsInfo | null = null, loadLibrary: (info: HlsInfo) => Promise<HlsStatic> = loadHlsLibrary) {
    this.hls = hls
    this.loadLibrary = loadLibrary
    this.decodeRetries = decodeRetries
    this.audio = audio
    this.primary = primary
    this.fallback = fallback
    this.delays = delays
    this.onState = onState
    this.bind(audio)
  }

  /** Neues Audio-Element (etwa ohne Klanganalyse), läuft an derselben Stelle weiter. */
  replaceAudio(audio: HTMLAudioElement): void {
    const playing = this.wanted
    this.dropEngine()
    this.audio.pause()
    this.audio.removeAttribute('src')
    this.audio = audio
    this.bind(audio)
    if (playing) void this.start()
  }

  private bind(audio: HTMLAudioElement): void {
    audio.preload = 'none'
    audio.addEventListener('playing', () => {
      this.attempt = 0
      this.decodeAttempts = 0
      if (this.usesHls()) { this.hlsErrors = 0; this.hlsPlayed = true }
      this.set('playing')
    })
    audio.addEventListener('waiting', () => { if (this.wanted && this.state === 'playing') this.set('loading') })
    audio.addEventListener('error', () => this.failure())
    audio.addEventListener('ended', () => this.failure())
  }

  /** Stream, der in diesem Browser läuft: AAC, wenn möglich, sonst der Ersatz. */
  source(): StreamInfo | null {
    const canPlay = (s: StreamInfo | null): boolean => !!s && (s.type === '' || this.audio.canPlayType(s.type.split(';')[0] ?? '') !== '')
    if (!this.useFallback && canPlay(this.primary)) return this.primary
    if (this.fallback && canPlay(this.fallback)) return this.fallback
    return this.primary ?? this.fallback
  }

  /** Läuft gerade HLS (oder soll es beim nächsten Start laufen)? */
  usesHls(): boolean {
    return this.hls !== null && !this.hlsOff
  }

  async start(): Promise<void> {
    this.wanted = true
    this.clearTimer()
    if (this.usesHls()) return this.startHls(this.hls as HlsInfo)
    const source = this.source()
    if (!source) return this.set('failed')
    this.set(this.attempt > 0 ? 'retrying' : 'loading')
    // Neu laden statt fortsetzen: Ein Live-Stream soll beim Start den aktuellen Ton spielen.
    const url = new URL(source.url)
    if (this.attempt > 0 || this.decodeAttempts > 0) url.searchParams.set('_r', String(Date.now()))
    this.audio.src = url.toString()
    try {
      await this.audio.play()
    } catch (e) {
      if ((e as DOMException)?.name === 'NotAllowedError') {
        this.wanted = false
        this.set('idle')
        return
      }
      this.failure()
    }
  }

  private async startHls(hls: HlsInfo): Promise<void> {
    this.set(this.hlsErrors > 0 ? 'retrying' : 'loading')
    this.dropEngine()
    if (this.audio.canPlayType(NATIVE_HLS_TYPE) !== '') {
      this.audio.src = hls.url
    } else {
      let library: HlsStatic
      try {
        library = await this.loadLibrary(hls)
      } catch {
        // Das Stück mit hls.js kam nicht an, etwa weil die Seite fremde Skripte sperrt.
        return this.leaveHls()
      }
      if (!this.wanted || !this.usesHls()) return
      if (!library.isSupported()) return this.leaveHls()
      // Ohne Worker und ohne Metadaten-Spur: Beide bräuchten auf fremden Seiten eine eigene Freigabe in deren
      // Content-Security-Policy (worker-src, media-src data:). Den Titel liefert now-playing.json.
      const engine = new library({ enableWorker: false, enableID3MetadataCues: false, enableEmsgMetadataCues: false, enableDateRangeMetadataCues: false })
      this.engine = engine
      engine.on(HLS_ERROR, (_event, data) => this.hlsError(engine, data))
      engine.on(HLS_FRAG_LOADED, () => { if (this.engine === engine) this.hlsErrors = 0 })
      engine.loadSource(hls.url)
      engine.attachMedia(this.audio)
    }
    try {
      await this.audio.play()
    } catch (e) {
      if ((e as DOMException)?.name === 'NotAllowedError') {
        this.wanted = false
        this.dropEngine()
        this.set('idle')
        return
      }
      // Mit hls.js meldet die Bibliothek, was schiefging; der Browser selbst nur über das Audio-Element.
      if (this.engine === null) this.failure()
    }
  }

  /** Fehler von hls.js: Eine fehlende Hauptliste beendet HLS sofort, alles andere erst nach max_errors in Folge. */
  private hlsError(engine: HlsLike, data: HlsErrorData): void {
    if (this.engine !== engine || !this.wanted) return
    // Ein abgelaufener Link kommt als 403 auf ein Segment: Die neu geladene Liste nennt frische Links.
    const refused = data.details === HLS_FRAG_LOAD_ERROR && data.response?.code === HLS_LINK_REFUSED
    if (!data.fatal && !refused) return
    if (HLS_MANIFEST_ERRORS.includes(data.details ?? '')) return this.leaveHls()
    this.hlsErrors++
    if (this.hlsErrors >= (this.hls?.max_errors ?? 1)) return this.leaveHls()
    if (data.type === HLS_MEDIA_ERROR) engine.recoverMediaError()
    else engine.startLoad(-1)
  }

  /** HLS aufgeben und mit dem Icecast-Stream weiterspielen. */
  private leaveHls(): void {
    this.hlsOff = true
    this.hlsErrors = 0
    this.dropEngine()
    this.attempt = 0
    if (this.wanted) void this.start()
  }

  private dropEngine(): void {
    this.engine?.destroy()
    this.engine = null
  }

  stop(): void {
    this.wanted = false
    this.clearTimer()
    this.attempt = 0
    this.decodeAttempts = 0
    this.hlsErrors = 0
    this.hlsPlayed = false
    this.dropEngine()
    this.audio.pause()
    this.audio.removeAttribute('src')
    this.audio.load()
    this.set('idle')
  }

  toggle(): void {
    if (this.wanted && this.state !== 'failed') this.stop()
    // Ein neuer Start versucht HLS wieder, auch wenn zuletzt der Icecast-Stream einsprang.
    else { this.attempt = 0; this.hlsOff = false; void this.start() }
  }

  private failure(): void {
    if (!this.wanted) return
    // HLS im Browser selbst: Ein Fehler vor dem ersten Ton heißt, dass die Hauptliste fehlt; danach zählt er.
    if (this.usesHls()) {
      if (this.engine !== null) return
      this.hlsErrors++
      if (!this.hlsPlayed || this.hlsErrors >= (this.hls?.max_errors ?? 1)) return this.leaveHls()
      void this.start()
      return
    }
    // Dekodierfehler: Der Startpuffer eines AAC-Streams beginnt manchmal mitten im Frame, und der Browser bricht ab.
    // Eine neue Verbindung beginnt an anderer Stelle, deshalb sofort noch einmal mit demselben Stream.
    if (this.audio.error?.code === MEDIA_ERR_DECODE && this.decodeAttempts < this.decodeRetries) {
      this.decodeAttempts++
      void this.start()
      return
    }
    // Erster Fehler mit AAC: sofort auf den Ersatz, falls vorhanden.
    if (!this.useFallback && this.fallback && this.source() === this.primary) {
      this.useFallback = true
      void this.start()
      return
    }
    const delay = this.delays[this.attempt]
    if (delay === undefined) {
      this.wanted = false
      this.audio.removeAttribute('src')
      this.set('failed')
      return
    }
    this.attempt++
    this.set('retrying')
    this.clearTimer()
    this.timer = setTimeout(() => void this.start(), delay * 1000)
  }

  private clearTimer(): void {
    if (this.timer !== null) clearTimeout(this.timer)
    this.timer = null
  }

  private set(state: PlaybackState): void {
    if (this.state === state) return
    this.state = state
    this.onState(state)
  }
}
