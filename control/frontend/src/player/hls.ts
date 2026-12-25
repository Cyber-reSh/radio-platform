import type { HlsInfo } from './types'

/** MIME-Typ, mit dem Browser sagen, dass sie HLS selbst spielen (Safari, iOS). */
export const NATIVE_HLS_TYPE = 'application/vnd.apple.mpegurl'

/** Ereignisse und Fehlerkennungen von hls.js, soweit der Player sie braucht. */
export const HLS_ERROR = 'hlsError'
export const HLS_FRAG_LOADED = 'hlsFragLoaded'
export const HLS_MEDIA_ERROR = 'mediaError'
export const HLS_FRAG_LOAD_ERROR = 'fragLoadError'
/** Die Hauptliste fehlt oder ist unlesbar: HLS gibt es für diesen Sender gerade nicht. */
export const HLS_MANIFEST_ERRORS = ['manifestLoadError', 'manifestLoadTimeOut', 'manifestParsingError']
/** Antwort des Servers auf einen abgelaufenen oder ungültigen Segmentlink. */
export const HLS_LINK_REFUSED = 403

export interface HlsErrorData {
  fatal?: boolean
  type?: string
  details?: string
  response?: { code?: number }
}

/** Der Teil von hls.js, den der Player nutzt. */
export interface HlsLike {
  loadSource(url: string): void
  attachMedia(media: HTMLMediaElement): void
  startLoad(position?: number): void
  recoverMediaError(): void
  destroy(): void
  on(event: string, listener: (event: string, data: HlsErrorData) => void): void
}

export interface HlsStatic {
  new (config?: Record<string, unknown>): HlsLike
  isSupported(): boolean
}

declare global {
  interface Window {
    /** Setzt das Stück player-hls.js, sobald es geladen ist. */
    RadioPlayerHls?: HlsStatic
  }
}

let pending: Promise<HlsStatic> | null = null

/**
 * Lädt hls.js als eigenes Stück neben player.js, einmal je Seite. Nur Browser ohne eigenes HLS brauchen es; die
 * Player-Datei selbst bleibt klein.
 */
export function loadHlsLibrary(info: HlsInfo): Promise<HlsStatic> {
  if (window.RadioPlayerHls) return Promise.resolve(window.RadioPlayerHls)
  pending ??= new Promise<HlsStatic>((resolve, reject) => {
    const script = document.createElement('script')
    script.src = info.script_url
    script.async = true
    if (info.script_integrity) {
      script.integrity = info.script_integrity
      script.crossOrigin = 'anonymous'
    }
    script.onload = () => (window.RadioPlayerHls ? resolve(window.RadioPlayerHls) : reject(new Error('hls')))
    script.onerror = () => reject(new Error('hls'))
    document.head.append(script)
  }).finally(() => {
    // Danach steht die Klasse am Fenster; nach einem Fehler beginnt der nächste Versuch von vorn.
    pending = null
  })
  return pending
}
