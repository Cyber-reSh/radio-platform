/**
 * Zeiträume, Abfragen und Zahlenformate der Statistik. Alle Tage sind Ortszeit des Senders; „bis“ zählt mit.
 */

export interface StatsTotals {
  sessions: number
  listening_seconds: number
  listening_hours: number
  average_duration_seconds: number | null
  average_concurrent: number | null
  peak_concurrent: number | null
  listeners: { day: number | null; week: number | null; month: number | null }
  /** true: Es gibt nur einen laufenden Tag, eine laufende Woche oder einen laufenden Monat; dem Wert fehlen noch Hörer. */
  listeners_running: { day: boolean; week: boolean; month: boolean }
}

export interface StatsRow {
  period?: string
  weekday?: number
  hour?: number
  /** null: ohne Erfassung oder in der Zukunft; 0: Niemand hat gehört. */
  sessions: number | null
  listening_seconds: number | null
  average_duration_seconds?: number | null
  average_concurrent?: number | null
  peak_concurrent?: number | null
  share_percent?: number | null
  [key: string]: string | number | null | undefined
}

export interface StatsResponse {
  station: string
  from: string
  to: string
  timezone: string
  group: string
  definitions: { min_session_duration_seconds: number; session_merge_gap_seconds: number }
  totals: StatsTotals
  /** Ein laufender Zeitraum wird bis zu dieser vollen Stunde verglichen; null: Er ist abgeschlossen. */
  compared_until?: string | null
  /** Kennzahlen des laufenden Zeitraums bis compared_until, Grundlage des Vergleichs. */
  compared?: StatsTotals | null
  /** null: Die Erfassung deckt den Vergleichszeitraum nicht ab. */
  previous: StatsTotals | null
  previous_year: StatsTotals | null
  recorded_since?: string | null
  rows: StatsRow[]
}

/** Antwort mit totals=0: nur die Zeilen der Gruppierung. */
export type StatsRows = Pick<StatsResponse, 'station' | 'from' | 'to' | 'timezone' | 'group' | 'definitions' | 'rows'>

/** Hörgewohnheiten: Tage der Woche und Aufteilung, wie die API sie nennt. */
export type HabitDays = 'all' | 'workdays' | 'weekend'
export type HabitMedium = 'device' | 'player' | 'channel' | 'stream'

export interface HabitHour {
  hour: number
  /** null: Diese Stunde ist im Zeitraum nicht erfasst. */
  sessions: number | null
  listening_seconds: number | null
  average_concurrent: number | null
  /** Median der Sitzungen, die in dieser Stunde begannen. */
  typical_duration_seconds: number | null
}

export interface HabitDuration { duration: string; sessions: number; sessions_percent: number | null; listening_seconds: number }

export interface HabitMediumRow {
  /** Leer: unbekannt; null: die übrigen Medien zusammen (others). */
  medium: string | null
  others: number
  sessions: number
  listening_seconds: number
  share_percent: number | null
  typical_duration_seconds: number | null
  strongest_hour: number
  /** Hörsekunden je Stunde des Tages. */
  hours: number[]
}

export interface HabitsResponse {
  station: string
  from: string
  to: string
  days: HabitDays
  by: HabitMedium
  sessions: number
  typical_duration_seconds: number | null
  hours: HabitHour[]
  durations: HabitDuration[]
  media: HabitMediumRow[]
}

export interface StatsQuery { from: string; to: string; stream: string; channel: string }

export type PresetKey = 'this_month' | 'last_month' | 'last_7' | 'last_30' | 'today'

export const PRESETS: { key: PresetKey; label: string }[] = [
  { key: 'today', label: 'Heute' },
  { key: 'last_7', label: 'Letzte 7 Tage' },
  { key: 'last_30', label: 'Letzte 30 Tage' },
  { key: 'this_month', label: 'Dieser Monat' },
  { key: 'last_month', label: 'Letzter Monat' },
]

export function isoDate(date: Date): string {
  const pad = (n: number): string => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

export function presetRange(key: PresetKey, today: Date = new Date()): { from: string; to: string } {
  const day = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  const back = (days: number): Date => new Date(day.getFullYear(), day.getMonth(), day.getDate() - days)
  switch (key) {
    case 'today': return { from: isoDate(day), to: isoDate(day) }
    case 'last_7': return { from: isoDate(back(6)), to: isoDate(day) }
    case 'last_30': return { from: isoDate(back(29)), to: isoDate(day) }
    case 'last_month': return {
      from: isoDate(new Date(day.getFullYear(), day.getMonth() - 1, 1)),
      to: isoDate(new Date(day.getFullYear(), day.getMonth(), 0)),
    }
    default: return { from: isoDate(new Date(day.getFullYear(), day.getMonth(), 1)), to: isoDate(day) }
  }
}

/** Abfrageparameter ohne leere Filter, damit Adressen kurz und Lesezeichen stabil bleiben. */
/** Adresse einer Auswertung; mit totals = false kommen nur die Zeilen, ohne Kennzahlen und Vergleiche. */
export function statsParams(query: StatsQuery, group?: string, totals = true): string {
  const params = new URLSearchParams({ from: query.from, to: query.to })
  if (query.stream) params.set('stream', query.stream)
  if (query.channel) params.set('channel', query.channel)
  if (group) params.set('group', group)
  if (!totals) params.set('totals', '0')

  return params.toString()
}

/** Tage von „von“ bis einschließlich „bis“. */
export function rangeDays(from: string, to: string): number {
  const [a, b] = [new Date(`${from}T00:00:00`), new Date(`${to}T00:00:00`)]

  return Math.round((b.getTime() - a.getTime()) / 86_400_000) + 1
}

const integer = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 })
const oneDecimal = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })
const twoDecimals = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

export function formatInt(value: number | null | undefined): string {
  return value === null || value === undefined ? '–' : integer.format(value)
}

/** Gleichzeitige Hörer: unter 10 mit zwei Stellen, damit kleine Sender keine Reihe von „0,0“ sehen. */
export function formatConcurrent(value: number | null | undefined): string {
  if (value === null || value === undefined) return '–'

  return value < 10 ? twoDecimals.format(value) : oneDecimal.format(value)
}

export function formatHours(seconds: number | null | undefined): string {
  return seconds === null || seconds === undefined ? '–' : oneDecimal.format(seconds / 3600)
}

export function formatPercent(value: number | null | undefined): string {
  return value === null || value === undefined ? '–' : `${oneDecimal.format(value)} %`
}

export function formatDuration(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) return '–'
  const minutes = Math.floor(seconds / 60)
  if (minutes >= 60) return `${Math.floor(minutes / 60)} Std. ${String(minutes % 60).padStart(2, '0')} Min.`

  return `${minutes} Min. ${String(Math.floor(seconds) % 60).padStart(2, '0')} Sek.`
}

/** Veränderung gegenüber einem früheren Wert, etwa „+12,5 %“; null, wenn es keinen Vergleich gibt. */
export function change(now: number | null | undefined, before: number | null | undefined): { text: string; direction: 'up' | 'down' | 'flat' } | null {
  if (now === null || now === undefined || before === null || before === undefined || before <= 0) return null
  const percent = ((now - before) / before) * 100
  if (Math.abs(percent) < 0.05) return { text: '±0,0 %', direction: 'flat' }

  return { text: `${percent > 0 ? '+' : '−'}${oneDecimal.format(Math.abs(percent))} %`, direction: percent > 0 ? 'up' : 'down' }
}

export const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']

/** Stunde des Tages als Spanne, etwa „07–08 Uhr“. */
export function hourSpan(hour: number): string {
  return `${String(hour).padStart(2, '0')}–${String((hour + 1) % 24).padStart(2, '0')} Uhr`
}

/** Obere Grenze einer Achse: eine runde Zahl ab dem größten Wert. */
export function axisCeiling(max: number): number {
  if (max <= 0) return 1
  const magnitude = 10 ** Math.floor(Math.log10(max))

  return ([1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].find((step) => step * magnitude >= max) ?? 10) * magnitude
}

const axisNumber = new Intl.NumberFormat('de-DE', { maximumSignificantDigits: 3 })

/** Beschriftung einer Achse; auch die halbe Höhe steht genau da, etwa „7,5“. */
export function axisLabel(value: number): string {
  return axisNumber.format(value)
}

/** Bezeichnung einer Zeile der Aufteilung, etwa „Hamburg, DE“ oder „unbekannt“. */
export function rowLabel(row: StatsRow, group: string, names: Record<string, string> = {}): string {
  const parts = (keys: string[]): string => keys.map((k) => String(row[k] ?? '')).filter((p) => p !== '').join(', ') || 'unbekannt'
  switch (group) {
    case 'region': return parts(['region', 'country'])
    case 'city': return parts(['city', 'region'])
    case 'channel': return names[String(row.channel ?? '')] ?? parts(['channel'])
    case 'show': return String(row.show ?? 'unbekannt')
    case 'site': return String(row.site ?? '') || 'direkt oder unbekannt'
    default: return parts([group])
  }
}
