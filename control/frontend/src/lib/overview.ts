import { onBeforeUnmount, onMounted, reactive } from 'vue'
import { api, errorMessage } from '@/api'
import { RETRY_SECONDS, startPolling } from '@/lib/polling'
import type { AlertKind, OverviewResponse, OverviewStation, State } from '@/types'

interface OverviewState {
  data: OverviewResponse | null
  error: string
  fetchedAt: number | null
}

/**
 * Stand des Leitstands. Kopfzeile (Glocke) und Startseite lesen denselben Stand; solange eine von beiden sichtbar ist,
 * läuft genau eine Abfrage.
 */
export const overview = reactive<OverviewState>({ data: null, error: '', fetchedAt: null })

let subscribers = 0
let stop: (() => void) | null = null

async function load(): Promise<number> {
  try {
    overview.data = await api<OverviewResponse>('GET', '/api/overview')
    overview.error = ''
    overview.fetchedAt = Date.now()
  } catch (e) {
    overview.error = errorMessage(e)
  }

  return overview.data?.refresh_seconds ?? RETRY_SECONDS
}

/** Meldet einen Leser an; die Rückgabe meldet ihn wieder ab. Mit dem letzten Leser endet die Abfrage, und der Stand wird geleert. */
export function subscribeOverview(): () => void {
  subscribers += 1
  if (subscribers === 1) stop = startPolling(load)
  let done = false

  return () => {
    if (done) return
    done = true
    subscribers -= 1
    if (subscribers === 0) {
      stop?.()
      stop = null
      overview.data = null
      overview.error = ''
      overview.fetchedAt = null
    }
  }
}

export function useOverview(): OverviewState {
  let unsubscribe: (() => void) | null = null
  onMounted(() => (unsubscribe = subscribeOverview()))
  onBeforeUnmount(() => unsubscribe?.())

  return overview
}

const ORDER: Record<State, number> = { error: 0, warn: 1, ok: 2, off: 3 }

/** Störungen zuerst, dann Hinweise, laufende und ausgeschaltete Sender; innerhalb einer Stufe nach Name. */
export function sortStations(stations: OverviewStation[]): OverviewStation[] {
  return [...stations].sort((a, b) => ORDER[a.state] - ORDER[b.state] || a.name.localeCompare(b.name, 'de'))
}

export function stateLabel(station: OverviewStation): string {
  if (station.state === 'off') return 'ausgeschaltet'
  if (station.problems.length > 0) return station.problems.join(', ')

  return 'läuft'
}

/** Ein Satz über alle Sender des Kontos, für den Vorspann der Startseite. */
export function summaryLine(stations: OverviewStation[]): string {
  const enabled = stations.filter((s) => s.state !== 'off')
  const disturbed = enabled.filter((s) => s.state === 'error').length
  const hinted = enabled.filter((s) => s.state === 'warn').length

  if (stations.length === 0) return 'Sobald ein Sender angelegt ist, siehst du hier, ob er läuft.'
  if (enabled.length === 0) return stations.length === 1 ? 'Der Sender ist ausgeschaltet.' : 'Alle Sender sind ausgeschaltet.'
  if (disturbed > 0) {
    return enabled.length === 1 ? 'Der Sender hat eine Störung.' : `${disturbed} von ${enabled.length} Sendern ${disturbed === 1 ? 'hat' : 'haben'} eine Störung.`
  }
  if (hinted > 0) {
    return enabled.length === 1 ? 'Beim Sender gibt es einen Hinweis.' : `Bei ${hinted} von ${enabled.length} Sendern gibt es einen Hinweis.`
  }

  return enabled.length === 1 ? 'Der Sender läuft.' : `Alle ${enabled.length} Sender laufen.`
}

const alertTime = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

const ALERTS: Record<AlertKind, string> = {
  source_down: 'Alarm',
  source_back: 'Entwarnung',
  source_silent: 'Alarm, nur Stille',
  sound_back: 'Entwarnung',
  source_rejected: 'Warnung, Anmeldungen abgelehnt',
  host_missing: 'Warnung, DNS-Eintrag fehlt',
  encoder_fallback: 'Warnung, letzte Änderung läuft nicht',
  encoder_current: 'Entwarnung',
}

export function alertText(alert: OverviewStation['last_alert']): string {
  if (!alert) return '–'

  return `${ALERTS[alert.kind]} · ${alertTime.format(new Date(alert.sent_at))}`
}
