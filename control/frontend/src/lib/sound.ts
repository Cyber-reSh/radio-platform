/**
 * Klang eines Senders: Typen der Schnittstelle und Hilfen für Anzeige, Pläne und Messwerte.
 */

export type SoundValue = number | boolean
export type SoundValues = Record<string, SoundValue>

export interface SoundParameter {
  key: string
  stage: string
  label: string
  type: 'float' | 'bool'
  default: SoundValue
  description: string
  min: number | null
  max: number | null
  step: number | null
  unit: string
  advanced: boolean
}

export interface SoundStageInfo {
  key: string
  label: string
  description: string
}

export interface SoundPreset {
  key: string
  label: string
  description: string
  values: SoundValues
}

export interface SoundDescription {
  stages: SoundStageInfo[]
  parameters: SoundParameter[]
  presets: SoundPreset[]
}

export type PlanMode = 'now' | 'at' | 'quietest' | 'no_listeners'

export interface SoundPlan {
  id: string
  target_enabled: boolean
  mode: PlanMode
  run_at: string | null
  window_start: string | null
  deadline: string | null
  on_deadline: 'run' | 'cancel'
  early_when_empty: boolean
  status: string
  zero_since: string | null
  created_by: string | null
}

export interface SoundState {
  enabled: boolean
  on_air: SoundValues
  draft: SoundValues
  on_air_preset: string
  draft_preset: string
  pending_draft: boolean
  applied_at: string | null
  applied_by: string | null
  switch_restarts: boolean
  plan: SoundPlan | null
  can_edit: boolean
  settings: { meter_interval_ms: number; draft_debounce_ms: number; preview_idle_seconds: number; preview_max_seconds: number }
}

export interface SoundResponse {
  parameters: SoundDescription
  sound: SoundState
}

export interface SoundChange {
  sound: SoundState
  notice: string | null
}

export interface LevelMeter {
  momentary: number | null
  short: number | null
  peak: number | null
}

export interface ProcessedMeter extends LevelMeter {
  processed?: number | boolean | null
  agc_gain: number | null
  limiter_gain: number | null
}

export interface SoundMeters {
  measuring_seconds: number
  input: LevelMeter
  air: ProcessedMeter
  preview: ProcessedMeter & { active: boolean; clients: number }
}

export interface PreviewState {
  active: boolean
  clients: number
  processed: boolean
}

export interface Suggestion {
  at: string
  expected_listeners: number
  basis: 'weekday' | 'all_days'
  days: number
}

/** Die Kurzzeit-Lautheit misst über 3 Sekunden; davor ist der Wert noch nicht voll. */
export const METER_WARMUP_SECONDS = 3

/** Untere Grenze der Pegelbalken in dB. */
export const METER_FLOOR_DB = -60

const decimal = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 2 })

/** „−1,5 dB“, „40 Hz“, „2,5:1“. Das echte Minuszeichen liest sich in Zahlenkolonnen besser. */
export function formatValue(parameter: SoundParameter, value: SoundValue): string {
  if (typeof value === 'boolean') return value ? 'an' : 'aus'
  const number = decimal.format(value).replace('-', '−')
  if (parameter.unit === '') return number
  if (parameter.unit === ':1') return `${number}:1`

  return `${number} ${parameter.unit}`
}

/** Messwert in dB oder LUFS mit einer Nachkommastelle; fehlende Werte als Strich. */
export function formatLevel(value: number | null | undefined, unit = 'LUFS'): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '–'

  return `${new Intl.NumberFormat('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value).replace('-', '−')} ${unit}`
}

/** Breite eines Pegelbalkens in Prozent zwischen METER_FLOOR_DB und 0 dB. */
export function levelPercent(value: number | null | undefined): number {
  if (value === null || value === undefined || !Number.isFinite(value)) return 0

  return Math.round(Math.min(1, Math.max(0, (value - METER_FLOOR_DB) / -METER_FLOOR_DB)) * 100)
}

/** Regler einer Stufe; der Schalter der Stufe steht vorn. */
export function stageParameters(parameters: SoundParameter[], stage: string): SoundParameter[] {
  return parameters.filter((p) => p.stage === stage).sort((a, b) => Number(b.key === `${stage}_enabled`) - Number(a.key === `${stage}_enabled`))
}

/** Schlüssel, deren Entwurf vom Stand auf Sendung abweicht. */
export function changedKeys(draft: SoundValues, onAir: SoundValues): string[] {
  return Object.keys(draft).filter((key) => draft[key] !== onAir[key])
}

const timeFormat = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

export function formatTime(iso: string): string {
  return timeFormat.format(new Date(iso))
}

/** Ein Satz, was der Plan tut und wann. */
export function describePlan(plan: SoundPlan): string {
  const what = plan.target_enabled ? 'Die Bearbeitung geht an' : 'Die Bearbeitung geht aus'
  switch (plan.mode) {
    case 'at':
      return `${what}: ${formatTime(plan.run_at ?? '')}.`
    case 'quietest':
      return `${what} zur ruhigsten Zeit laut Hörerverlauf: ${formatTime(plan.run_at ?? '')}.${plan.early_when_empty ? ' Hört vorher niemand zu, schon dann.' : ''}`
    case 'no_listeners': {
      const end = plan.deadline ? formatTime(plan.deadline) : ''
      const after = plan.on_deadline === 'run' ? 'Danach wird trotzdem umgestellt.' : 'Danach entfällt die Umstellung.'

      return `${what}, sobald niemand zuhört, spätestens bis ${end}. ${after}`
    }
    default:
      return `${what} sofort.`
  }
}

/** „Mittwochs um diese Zeit im Schnitt 2,5 Hörer (4 Wochen)“. */
export function describeSuggestion(suggestion: Suggestion): string {
  const listeners = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 }).format(suggestion.expected_listeners)
  const basis = suggestion.basis === 'weekday'
    ? `aus ${suggestion.days} gleichen Wochentagen`
    : `aus ${suggestion.days} ${suggestion.days === 1 ? 'Tag' : 'Tagen'}, zu wenige gleiche Wochentage`

  return `${formatTime(suggestion.at)}: erwartet ${listeners} Hörer (${basis}).`
}

/** Wert aus `<input type="datetime-local">` als Zeitpunkt mit Zeitzone für die API. */
export function localInputToIso(value: string): string | null {
  if (!value) return null
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return null
  const offset = -date.getTimezoneOffset()
  const sign = offset >= 0 ? '+' : '-'
  const pad = (n: number): string => String(Math.floor(Math.abs(n))).padStart(2, '0')

  return `${value.length === 16 ? `${value}:00` : value}${sign}${pad(offset / 60)}:${pad(offset % 60)}`
}

/** Startwert für `<input type="datetime-local">`: jetzt plus Minuten, auf fünf Minuten gerundet. */
export function localInputIn(minutes: number, now = new Date()): string {
  const date = new Date(now.getTime() + minutes * 60_000)
  date.setMinutes(Math.ceil(date.getMinutes() / 5) * 5, 0, 0)
  const pad = (n: number): string => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** Ruft `fn` erst auf, wenn `ms` lang kein neuer Aufruf kam. `flush()` schickt einen wartenden Aufruf sofort. */
export function debounce<A extends unknown[]>(fn: (...args: A) => void, ms: number): { call: (...args: A) => void; flush: () => void; cancel: () => void } {
  let timer: ReturnType<typeof setTimeout> | undefined
  let pending: A | null = null

  return {
    call(...args: A) {
      pending = args
      clearTimeout(timer)
      timer = setTimeout(() => {
        const next = pending
        pending = null
        if (next) fn(...next)
      }, ms)
    },
    flush() {
      clearTimeout(timer)
      const next = pending
      pending = null
      if (next) fn(...next)
    },
    cancel() {
      clearTimeout(timer)
      pending = null
    },
  }
}
