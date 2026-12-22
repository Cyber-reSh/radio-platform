import { fetchLevels, levelFromDb } from './feed'
import type { MeterMode } from './types'

/** Bänder des Spektrums und Spitzenhaltung der Pegelanzeige. */
const BANDS = 24
const PEAK_FALL_PER_FRAME = 0.012

/**
 * Pegelanzeige auf einer Zeichenfläche. Misst den laufenden Ton im Browser (Web Audio). Liefert der Browser keine
 * Tondaten, holt sie die Messwerte des Encoders vom Server. `onFallback` bekommt Bescheid, damit der Ton über ein
 * Audio-Element ohne Analyse weiterläuft.
 */
export class Meter {
  private context: AudioContext | null = null
  private analyser: AnalyserNode | null = null
  private data: Uint8Array<ArrayBuffer> = new Uint8Array(0)
  private frame = 0
  private silentSince = 0
  private server = false
  private serverTimer: ReturnType<typeof setInterval> | null = null
  private serverValue = 0
  private peaks: number[] = []
  private running = false
  private lastDraw = 0

  private canvas: HTMLCanvasElement
  private mode: MeterMode
  private probeMs: number
  private levelsUrl: string
  private levelsPollMs: number
  private onFallback: () => void
  private color: () => string
  private reducedMotion: boolean

  constructor(canvas: HTMLCanvasElement, mode: MeterMode, probeMs: number, levelsUrl: string, levelsPollMs: number, onFallback: () => void, color: () => string, reducedMotion: boolean) {
    this.canvas = canvas
    this.mode = mode
    this.probeMs = probeMs
    this.levelsUrl = levelsUrl
    this.levelsPollMs = levelsPollMs
    this.onFallback = onFallback
    this.color = color
    this.reducedMotion = reducedMotion
  }

  /** Klanganalyse nur, wo der Browser sie zuverlässig liefert; iOS gibt bei Live-Streams oft nur Stille heraus. */
  static browserCanAnalyse(): boolean {
    if (typeof window === 'undefined' || !('AudioContext' in window)) return false
    const ua = navigator.userAgent
    const iOS = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
    return !iOS
  }

  attach(audio: HTMLAudioElement): void {
    if (this.mode === 'off' || this.server || this.context) return
    if (!Meter.browserCanAnalyse()) { this.useServer(); return }
    try {
      audio.crossOrigin = 'anonymous'
      this.context = new AudioContext()
      const source = this.context.createMediaElementSource(audio)
      this.analyser = this.context.createAnalyser()
      this.analyser.fftSize = 256
      this.analyser.smoothingTimeConstant = 0.72
      source.connect(this.analyser)
      this.analyser.connect(this.context.destination)
      this.data = new Uint8Array(this.analyser.frequencyBinCount)
    } catch {
      this.useServer()
    }
  }

  start(): void {
    if (this.mode === 'off') return
    void this.context?.resume()
    this.running = true
    this.silentSince = performance.now()
    if (this.server) this.pollServer()
    cancelAnimationFrame(this.frame)
    this.frame = requestAnimationFrame((now) => this.draw(now))
  }

  stop(): void {
    this.running = false
    if (this.serverTimer !== null) clearInterval(this.serverTimer)
    this.serverTimer = null
    this.serverValue = 0
    this.peaks = []
    this.paint(new Array<number>(this.bands()).fill(0))
  }

  /** Ruhebild: flache Balken, damit die Anzeige vor dem Start nicht als leere Lücke wirkt. */
  idle(): void {
    this.paint(new Array<number>(this.bands()).fill(0))
  }

  /** Ton bricht ab, solange der Browser analysiert (etwa ein Stream ohne CORS): weiter mit den Messwerten des Servers. */
  fallBackToServer(): void {
    if (!this.server) this.useServer()
  }

  get usesServer(): boolean {
    return this.server
  }

  private useServer(): void {
    this.server = true
    if (this.context) {
      void this.context.close()
      this.context = null
      this.analyser = null
      this.onFallback()
    }
    if (this.running) this.pollServer()
  }

  private pollServer(): void {
    if (this.serverTimer !== null) return
    const tick = async () => {
      // Im verdeckten Tab sieht niemand die Anzeige; jede Abfrage kostet auf dem Server Rechenzeit.
      if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return
      const levels = await fetchLevels(this.levelsUrl)
      this.serverValue = levelFromDb(levels?.momentary ?? levels?.peak ?? null)
    }
    void tick()
    this.serverTimer = setInterval(() => void tick(), this.levelsPollMs)
  }

  private bands(): number {
    return this.mode === 'spectrum' ? BANDS : 12
  }

  private values(now: number): number[] {
    const count = this.bands()
    if (this.server || !this.analyser) {
      // Messwert vom Server: ein Pegel, als Säule mit leichter Staffelung nach außen.
      return Array.from({ length: count }, (_, i) => this.serverValue * (1 - Math.abs(i - (count - 1) / 2) / count * 0.6))
    }
    this.analyser.getByteFrequencyData(this.data)
    let sum = 0
    for (const v of this.data) sum += v
    if (sum === 0) {
      if (now - this.silentSince > this.probeMs) this.useServer()
    } else {
      this.silentSince = now
    }
    const out: number[] = []
    // Logarithmische Bänder: Bässe links, Höhen rechts, wie am Mischpult.
    const bins = this.data.length
    for (let b = 0; b < count; b++) {
      const from = Math.floor((bins * 0.9) ** (b / count))
      const to = Math.max(from + 1, Math.floor((bins * 0.9) ** ((b + 1) / count)))
      let max = 0
      for (let i = from; i < to && i < bins; i++) max = Math.max(max, this.data[i] ?? 0)
      out.push(max / 255)
    }
    return out
  }

  private draw(now: number): void {
    if (!this.running) return
    const interval = this.reducedMotion ? 250 : 0
    if (now - this.lastDraw >= interval) {
      this.lastDraw = now
      this.paint(this.values(now))
    }
    this.frame = requestAnimationFrame((t) => this.draw(t))
  }

  private paint(values: number[]): void {
    const ctx = this.canvas.getContext('2d')
    if (!ctx) return
    const ratio = window.devicePixelRatio || 1
    const w = this.canvas.clientWidth * ratio
    const h = this.canvas.clientHeight * ratio
    if (this.canvas.width !== w || this.canvas.height !== h) { this.canvas.width = w; this.canvas.height = h }
    ctx.clearRect(0, 0, w, h)
    const color = this.color()
    const gap = 2 * ratio
    const barW = Math.max(1, (w - gap * (values.length - 1)) / values.length)
    values.forEach((v, i) => {
      const x = i * (barW + gap)
      const barH = Math.max(ratio * 1.5, v * h)
      ctx.globalAlpha = 0.35 + 0.65 * v
      ctx.fillStyle = color
      ctx.beginPath()
      ctx.roundRect(x, h - barH, barW, barH, Math.min(barW / 2, 2 * ratio))
      ctx.fill()
      if (!this.reducedMotion) {
        const peak = Math.max(v, (this.peaks[i] ?? 0) - PEAK_FALL_PER_FRAME)
        this.peaks[i] = peak
        if (peak > 0.02) {
          ctx.globalAlpha = 0.9
          ctx.fillRect(x, h - peak * h - ratio * 2, barW, ratio * 1.5)
        }
      }
    })
    ctx.globalAlpha = 1
  }
}
