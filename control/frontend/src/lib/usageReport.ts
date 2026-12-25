import { formatDateTime } from '@/format'
import { isoDate } from './stats'

/** Angaben zu einem Tonträger, die sich nachtragen lassen. */
export const DETAIL_FIELDS = ['artist', 'title', 'album', 'label', 'label_code', 'isrc', 'catalogue_number'] as const
export type DetailField = (typeof DETAIL_FIELDS)[number]
export type TitleShow = 'open' | 'all' | 'spoken'
export type GapReason = 'no_source' | 'no_title' | 'unknown' | 'long_title'

export interface UsageGap { from: string; to: string; seconds: number; reasons: GapReason[]; title: string | null }

export interface UsageSummary {
  from: string
  to: string
  broadcasts: number
  titles: number
  open_titles: number
  spoken: number
  music_seconds: number
  airtime_seconds: number
  airtime_complete: boolean
  music_percent: number | null
  home_country: string
  average_home_listeners: number | null
  foreign_percent: number | null
  listeners_per_day: number | null
  gaps: { total: number; rows: UsageGap[] }
}

export type UsageTitle = Record<DetailField, string | null> & {
  raw_title: string
  added: Partial<Record<DetailField, string>>
  is_music: boolean
  missing: string[]
  broadcasts: number
  played_seconds: number
}

export interface UsageTitles { show: TitleShow; total: number; rows: UsageTitle[] }

export const MISSING_LABELS: Record<string, string> = {
  artist: 'Interpret', title: 'Titel', album: 'Album', label: 'Label', label_code: 'Labelcode', recording_id: 'ISRC oder Katalognummer',
}

export const GAP_LABELS: Record<GapReason, string> = {
  no_source: 'Keine Zuspielung oder nur Stille',
  no_title: 'Auf Sendung ohne Titelangabe',
  unknown: 'Grund nicht mehr feststellbar',
  long_title: 'Titel läuft auffällig lang',
}

export type UsagePresetKey = 'this_month' | 'last_month' | 'this_quarter' | 'last_quarter'

export const USAGE_PRESETS: { key: UsagePresetKey; label: string }[] = [
  { key: 'this_month', label: 'Dieser Monat' },
  { key: 'last_month', label: 'Letzter Monat' },
  { key: 'this_quarter', label: 'Dieses Quartal' },
  { key: 'last_quarter', label: 'Letztes Quartal' },
]

/** Laufende Zeiträume enden heute, abgeschlossene an ihrem letzten Tag. */
export function usageRange(key: UsagePresetKey, today: Date = new Date()): { from: string; to: string } {
  const year = today.getFullYear()
  const month = today.getMonth()
  const quarter = month - (month % 3)
  switch (key) {
    case 'last_month': return { from: isoDate(new Date(year, month - 1, 1)), to: isoDate(new Date(year, month, 0)) }
    case 'this_quarter': return { from: isoDate(new Date(year, quarter, 1)), to: isoDate(today) }
    case 'last_quarter': return { from: isoDate(new Date(year, quarter - 3, 1)), to: isoDate(new Date(year, quarter, 0)) }
    default: return { from: isoDate(new Date(year, month, 1)), to: isoDate(today) }
  }
}

const time = new Intl.DateTimeFormat('de-DE', { timeStyle: 'short' })

/** Beginn und Ende einer Lücke; endet sie am selben Tag, steht das Datum nur einmal da. */
export function gapSpan(from: string, to: string): string {
  const [start, end] = [new Date(from), new Date(to)]

  return `${formatDateTime(from)} bis ${start.toDateString() === end.toDateString() ? time.format(end) : formatDateTime(to)}`
}

/** Inhalt des Formulars für die Steuerung: leere Felder fallen weg, damit die gelieferten Angaben wieder gelten. */
export function detailsBody(rawTitle: string, form: Record<DetailField, string>, isMusic: boolean): Record<string, unknown> {
  const body: Record<string, unknown> = { raw_title: rawTitle, is_music: isMusic }
  for (const field of DETAIL_FIELDS) if (form[field].trim() !== '') body[field] = form[field].trim()

  return body
}
