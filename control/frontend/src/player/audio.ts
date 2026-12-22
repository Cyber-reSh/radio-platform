import type { PlaybackState, StreamInfo } from './types'

/** MediaError.MEDIA_ERR_DECODE */
const MEDIA_ERR_DECODE = 3

/**
 * Wiedergabe eines Live-Streams: wählt AAC oder den Ersatz, verbindet bei Abbruch nach den Wartezeiten neu und meldet
 * den Zustand. Nach dem letzten Versuch steht sie auf „failed“, bis jemand erneut startet.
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

  constructor(audio: HTMLAudioElement, primary: StreamInfo | null, fallback: StreamInfo | null, delays: number[], onState: (state: PlaybackState) => void, decodeRetries = 0) {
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
    this.audio.pause()
    this.audio.removeAttribute('src')
    this.audio = audio
    this.bind(audio)
    if (playing) void this.start()
  }

  private bind(audio: HTMLAudioElement): void {
    audio.preload = 'none'
    audio.addEventListener('playing', () => { this.attempt = 0; this.decodeAttempts = 0; this.set('playing') })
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

  async start(): Promise<void> {
    this.wanted = true
    this.clearTimer()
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

  stop(): void {
    this.wanted = false
    this.clearTimer()
    this.attempt = 0
    this.decodeAttempts = 0
    this.audio.pause()
    this.audio.removeAttribute('src')
    this.audio.load()
    this.set('idle')
  }

  toggle(): void {
    if (this.wanted && this.state !== 'failed') this.stop()
    else { this.attempt = 0; void this.start() }
  }

  private failure(): void {
    if (!this.wanted) return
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
