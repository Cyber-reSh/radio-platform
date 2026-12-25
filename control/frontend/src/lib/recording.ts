import { ApiError, api, apiFailure } from '@/api'
import type { State } from '@/types'

export type RecordingStateKey = 'off' | 'starting' | 'recording' | 'waiting' | 'paused' | 'silent'

export interface RecordingStream { template: string; name: string; codec: string; bitrate: number; bytes_per_day: number }

export interface RecordingOverview {
  enabled: boolean
  /** Null: Die Plattform wählt den ersten Stream der Liste. */
  stream: string | null
  streams: RecordingStream[]
  days: number
  days_default: boolean
  state: { key: RecordingStateKey; message: string | null; since: string | null }
  used_bytes: number
  free_bytes: number | null
  oldest_at: string | null
  recorded_days: string[]
  limits: { default_days: number; max_days: number; station_max_bytes: number; min_free_bytes: number; excerpt_max_minutes: number }
}

export interface RecordingFile { name: string; from: string; to: string; bytes: number; codec: string; url: string }
export interface RecordingGap { from: string; to: string }
export interface RecordingDay { day: string; files: RecordingFile[]; gaps: RecordingGap[] }
export interface ExcerptPart { url: string; from_byte: number; to_byte: number }
export interface RecordingExcerpt { filename: string; content_type: string; bytes: number; parts: ExcerptPart[]; gaps: RecordingGap[] }

export const RECORDING_STATES: Record<RecordingStateKey, { state: State; label: string }> = {
  off: { state: 'off', label: 'Mitschnitt aus' },
  starting: { state: 'off', label: 'Mitschnitt beginnt gleich' },
  recording: { state: 'ok', label: 'Mitschnitt läuft' },
  waiting: { state: 'warn', label: 'Mitschnitt wartet auf den Stream' },
  paused: { state: 'error', label: 'Mitschnitt pausiert' },
  silent: { state: 'error', label: 'Mitschnitt meldet sich nicht' },
}

const size = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 })
const dayName = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' })

/** Dateigrößen in den Schritten, in denen auch Festplatten angegeben sind (1 GB = 1000 MB). */
export function formatBytes(bytes: number): string {
  for (const [unit, step] of [['TB', 1e12], ['GB', 1e9], ['MB', 1e6]] as const) if (bytes >= step) return `${size.format(bytes / step)} ${unit}`

  return `${size.format(Math.ceil(bytes / 1e3))} KB`
}

/**
 * Uhrzeit am Sendeort. Die Schnittstelle liefert Zeiten mit der Zeitzone der Plattform; im Browser gilt vielleicht eine
 * andere, deshalb kommt die Uhrzeit aus dem Text.
 */
export function wallTime(iso: string): string {
  return iso.slice(11, 19)
}

export function dayLabel(day: string): string {
  return dayName.format(new Date(`${day}T00:00:00Z`))
}

/** Uhrzeit am Sendeort, `seconds` nach `iso`. */
export function wallTimeAfter(iso: string, seconds: number): string {
  return new Date(Date.parse(`${iso.slice(0, 19)}Z`) + Math.floor(seconds * 1000)).toISOString().slice(11, 19)
}

/** Uhrzeit aus einem Eingabefeld mit Sekunden; Browser lassen sie weg, wenn sie null sind. */
export function fullTime(value: string): string {
  return value.length === 5 ? `${value}:00` : value.slice(0, 8)
}

/** Datei und Stelle darin zu einer Uhrzeit des Tages; null, wenn zu dieser Zeit nichts aufgezeichnet ist. */
export function findTime(day: RecordingDay, time: string): { file: RecordingFile; seconds: number } | null {
  const target = Date.parse(`${day.day}T${fullTime(time)}Z`)
  for (const file of day.files) {
    const seconds = (target - Date.parse(`${file.from.slice(0, 19)}Z`)) / 1000
    const length = (Date.parse(file.to) - Date.parse(file.from)) / 1000
    if (seconds >= 0 && seconds < length) return { file, seconds }
  }

  return null
}

export function nextDay(day: string): string {
  return new Date(Date.parse(`${day}T00:00:00Z`) + 86_400_000).toISOString().slice(0, 10)
}

/** Beginn und Ende eines Ausschnitts in Ortszeit. Liegt das Ende vor dem Beginn, gilt der Folgetag. */
export function excerptSpan(day: string, from: string, to: string): { from: string; to: string } {
  const [start, end] = [fullTime(from), fullTime(to)]

  return { from: `${day}T${start}`, to: `${end > start ? day : nextDay(day)}T${end}` }
}

/** Dateien und Lücken eines Tages in der Reihenfolge der Sendung. */
export function dayRows(day: RecordingDay): ({ kind: 'file'; file: RecordingFile } | { kind: 'gap'; gap: RecordingGap })[] {
  const rows = [...day.files.map((file) => ({ kind: 'file' as const, file, at: Date.parse(file.from) })), ...day.gaps.map((gap) => ({ kind: 'gap' as const, gap, at: Date.parse(gap.from) }))]

  return rows.sort((a, b) => a.at - b.at)
}

/** Speicherbedarf für die gewählte Frist und was ihm im Weg steht. */
export function storageForecast(overview: RecordingOverview, bytesPerDay: number, days: number): { bytes: number; warning: string | null } {
  const bytes = bytesPerDay * days
  const { station_max_bytes: limit, min_free_bytes: reserve } = overview.limits
  if (bytes > limit) {
    return { bytes, warning: `Je Sender sind ${formatBytes(limit)} erlaubt. Damit bleiben nur etwa ${Math.floor(limit / bytesPerDay)} Tage; ältere Dateien fallen vorher weg. Wähle einen kleineren Stream, oder die Betreiber erhöhen den Speicher in den Einstellungen.` }
  }
  if (overview.free_bytes !== null && bytes - overview.used_bytes > overview.free_bytes - reserve) {
    return { bytes, warning: `Auf dem Server sind ${formatBytes(overview.free_bytes)} frei, davon bleiben ${formatBytes(reserve)} unberührt. Der Platz reicht für diese Frist nicht; ist er aufgebraucht, pausiert der Mitschnitt.` }
  }

  return { bytes, warning: null }
}

/**
 * Lädt die Teile eines Ausschnitts nacheinander und fügt sie aneinander. Jeder Teil muss genau so lang ankommen wie
 * bestellt; sonst fehlte im Ausschnitt unbemerkt Ton.
 */
export async function loadExcerpt(excerpt: RecordingExcerpt, onProgress: (loaded: number) => void, signal: AbortSignal): Promise<Blob> {
  const chunks: Uint8Array<ArrayBuffer>[] = []
  let loaded = 0
  for (const part of excerpt.parts) {
    const before = loaded
    try {
      const response = await fetch(part.url, { credentials: 'same-origin', headers: { Range: `bytes=${part.from_byte}-${part.to_byte}` }, signal })
      if (!response.ok) throw await apiFailure(response)
      if (response.status !== 206 || !response.body) throw incomplete()
      const reader = response.body.getReader()
      for (let chunk = await reader.read(); !chunk.done; chunk = await reader.read()) {
        chunks.push(chunk.value)
        loaded += chunk.value.length
        onProgress(loaded)
      }
    } catch (error) {
      if (error instanceof ApiError || signal.aborted) throw error
      throw new ApiError(0, 'network', 'Die Verbindung ist beim Laden des Ausschnitts abgerissen. Prüfe deine Internetverbindung und versuch es noch einmal.')
    }
    if (loaded - before !== part.to_byte - part.from_byte + 1) throw incomplete()
  }

  return new Blob(chunks, { type: excerpt.content_type })
}

function incomplete(): ApiError {
  return new ApiError(0, 'incomplete', 'Der Ausschnitt kam unvollständig an. Versuch es noch einmal; bleibt es dabei, lade die ganzen Dateien aus der Liste herunter.')
}

export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  // Der Browser liest die Datei erst nach dem Klick; sofort freigegeben, bliebe der Download leer.
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

export function requestExcerpt(slug: string, span: { from: string; to: string }): Promise<RecordingExcerpt> {
  return api<RecordingExcerpt>('POST', `/api/stations/${slug}/recording-excerpts`, span)
}
