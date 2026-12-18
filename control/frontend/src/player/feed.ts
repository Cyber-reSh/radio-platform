import type { Levels, NowPlayingData } from './types'

/** Fragt regelmäßig nach dem laufenden Titel; ruht, solange die Seite verborgen ist. */
export class Feed {
  private timer: ReturnType<typeof setTimeout> | null = null
  private stopped = true
  private last = ''

  private url: string
  private seconds: number
  private onData: (data: NowPlayingData) => void

  constructor(url: string, seconds: number, onData: (data: NowPlayingData) => void) {
    this.url = url
    this.seconds = seconds
    this.onData = onData
  }

  start(): void {
    if (!this.stopped) return
    this.stopped = false
    void this.tick()
  }

  stop(): void {
    this.stopped = true
    if (this.timer !== null) clearTimeout(this.timer)
    this.timer = null
  }

  private async tick(): Promise<void> {
    if (this.stopped) return
    if (typeof document === 'undefined' || document.visibilityState !== 'hidden') {
      try {
        const response = await fetch(this.url, { credentials: 'omit' })
        if (response.ok) {
          const text = await response.text()
          if (text !== this.last) {
            this.last = text
            const data = JSON.parse(text) as unknown
            if (isNowPlaying(data)) this.onData(data)
          }
        }
      } catch {
        // Netz kurz weg: Der nächste Durchlauf versucht es erneut, der Ton läuft davon unabhängig weiter.
      }
    }
    if (!this.stopped) this.timer = setTimeout(() => void this.tick(), this.seconds * 1000)
  }
}

/** Pegel vom Server (dBFS) als Anteil 0 … 1, -60 dB und leiser gelten als still. */
export function levelFromDb(db: number | null): number {
  if (db === null || !Number.isFinite(db)) return 0
  return Math.min(1, Math.max(0, (db + 60) / 60))
}

export async function fetchLevels(url: string): Promise<Levels | null> {
  try {
    const response = await fetch(url, { credentials: 'omit', cache: 'no-store' })
    return response.ok ? ((await response.json()) as Levels) : null
  } catch {
    return null
  }
}

/** Antwort im erwarteten Aufbau? Eine fremde oder halbe Antwort (Proxy, Wartungsseite) bleibt unbeachtet. */
export function isNowPlaying(data: unknown): data is NowPlayingData {
  if (typeof data !== 'object' || data === null) return false
  const d = data as Record<string, unknown>
  const station = d.station as Record<string, unknown> | undefined
  return typeof station === 'object' && station !== null && typeof station.name === 'string' && Array.isArray(d.history)
    && (d.track === null || (typeof d.track === 'object' && typeof (d.track as Record<string, unknown>).title === 'string'))
}
