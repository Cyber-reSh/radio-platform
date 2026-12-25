/** Daten des Players, wie control sie unter /player/<id>.json und /now-playing.json liefert. */

export type PlayerStyle = 'glass' | 'console' | 'station'
export type PlayerForm = 'bar' | 'capsule' | 'card' | 'button' | 'popup'
export type MeterMode = 'off' | 'level' | 'spectrum'
export type PlaybackState = 'idle' | 'loading' | 'playing' | 'retrying' | 'failed'

export interface PlayerOptions {
  style: PlayerStyle
  form: Exclude<PlayerForm, 'popup'>
  corner: 'bottom-right' | 'bottom-left' | 'bottom-center' | 'top-right' | 'top-left'
  offset: number
  theme: 'light' | 'dark' | 'auto'
  accent: string
  background: string | null
  logo: boolean
  cover: boolean
  meter: MeterMode
  history: boolean
  history_length: number
  listeners: boolean
  volume: number
  stream: string | null
  fallback_stream: string | null
  button_text: string
  host: string | null
  /** Laufende Sendung aus dem Sendeplan zeigen. */
  show: boolean
  /** HLS zuerst, der gewählte Stream als Rückfall. */
  hls: boolean
}

/** HLS für diesen Player; fehlt, wenn der Sender es nicht anbietet oder der Player es nicht gewählt hat. */
export interface HlsInfo {
  /** Hauptliste des Senders. */
  url: string
  /** hls.js als eigenes Stück, für Browser ohne eigenes HLS. */
  script_url: string
  script_integrity: string | null
  /** Fehler in Folge, nach denen der Player auf den Icecast-Stream wechselt. */
  max_errors: number
}

export interface StreamInfo {
  url: string
  type: string
}

export interface PlayerConfig {
  id: string
  version: string
  base_url: string
  popup_url: string
  now_playing_url: string
  levels_url: string
  station: { name: string; logo_url: string | null }
  options: PlayerOptions
  streams: Record<string, StreamInfo>
  hls?: HlsInfo | null
  timing: { poll_seconds: number; retry_delays: number[]; decode_retries?: number; meter_probe_ms: number; levels_poll_ms: number }
}

export interface Track {
  artist: string | null
  title: string
  cover_url: string | null
  started_at: string
}

/** Sendung aus dem Sendeplan mit Beginn und Ende. */
export interface Show {
  name: string
  start: string
  end: string
}

export interface NowPlayingData {
  station: { name: string; color: string | null; logo_url: string | null }
  live: boolean
  show?: Show | null
  next_show?: Show | null
  track: Track | null
  history: Track[]
  listeners: number | null
}

export interface Levels {
  peak: number | null
  momentary: number | null
  at: string
}
