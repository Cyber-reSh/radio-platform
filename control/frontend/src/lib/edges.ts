import type { EdgeGroup, EdgeNode, EdgeOverview, State } from '@/types'

const oneDecimal = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 })
const integer = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 })

/** Bandbreite in Mbit/s, unter 10 mit einer Nachkommastelle. */
export function formatMbit(bps: number | null): string {
  if (bps === null) return '–'
  const mbit = bps / 1_000_000

  return `${(mbit < 10 ? oneDecimal : integer).format(mbit)} Mbit/s`
}

export function formatCount(value: number | null): string {
  return value === null ? '–' : integer.format(value)
}

const NODE_STATES: Record<EdgeNode['state'], { state: State; label: string }> = {
  provisioning: { state: 'warn', label: 'wird eingerichtet' },
  ready: { state: 'off', label: 'bereit als Reserve' },
  active: { state: 'ok', label: 'aktiv' },
  draining: { state: 'warn', label: 'läuft aus' },
  deprovisioning: { state: 'warn', label: 'wird entfernt' },
  deprovisioned: { state: 'off', label: 'entfernt' },
}

/** Zustand eines Servers als Icon mit Wort. Nennt eas ihn nicht mehr, steht das vorn. */
export function nodeState(node: EdgeNode): { state: State; label: string } {
  if (!node.reported) return { state: 'error', label: 'von eas nicht mehr gemeldet' }

  return NODE_STATES[node.state] ?? { state: 'warn', label: node.state }
}

/** Zustand, Hörer und Bandbreite in einer Zeile für schmale Bildschirme; unbekannte Werte fallen weg. */
export function nodeSummary(node: EdgeNode): string {
  return [
    nodeState(node).label,
    node.listeners === null ? '' : `${formatCount(node.listeners)} Hörer`,
    node.tx_bps === null ? '' : formatMbit(node.tx_bps),
  ].filter(Boolean).join(' · ')
}

/** Anteil der Sendebandbreite, den ein Server gerade nutzt, in Prozent. */
export function nodeUsage(node: EdgeNode, groups: EdgeGroup[]): number | null {
  const group = groups.find((g) => g.name === node.group)
  if (!group || node.tx_bps === null) return null

  return Math.round((node.tx_bps / (group.capacity_tx_mbit * 1_000_000)) * 100)
}

/** Zustand einer Gruppe: Meldung von eas, Auslastung über der Schwelle oder alles ruhig. */
export function groupState(group: EdgeGroup): { state: State; label: string } {
  const status = group.status
  if (!status) return { state: 'off', label: 'noch kein Stand von eas' }
  if (status.message) return { state: 'warn', label: status.message }
  if (status.usage_percent !== null && status.usage_percent > group.scale_up_percent) {
    return { state: 'warn', label: `über der Schwelle von ${group.scale_up_percent} %` }
  }
  if (status.active < group.min_active) return { state: 'warn', label: `weniger als ${group.min_active} aktiv` }

  return { state: 'ok', label: 'im Rahmen' }
}

/** „2 aktiv · 1 Reserve · 1 unterwegs“; Zustände ohne Server fallen weg. */
export function groupCounts(group: EdgeGroup): string {
  const status = group.status
  if (!status) return '–'
  const parts = [
    `${status.active} aktiv`,
    status.ready ? `${status.ready} Reserve` : '',
    status.provisioning ? `${status.provisioning} unterwegs` : '',
    status.draining ? `${status.draining} ${status.draining === 1 ? 'läuft' : 'laufen'} aus` : '',
  ]

  return parts.filter(Boolean).join(' · ')
}

function plural(count: number, one: string, many: string): string {
  return `${integer.format(count)} ${count === 1 ? one : many}`
}

/** Fristen der Edge-Server in einem Satz, mit Stunden statt großer Minutenzahlen. */
export function drainSentence(settings: EdgeOverview['settings']): string {
  const minutes = settings.drain_max_duration_minutes
  const limit = minutes % 60 === 0 ? plural(minutes / 60, 'Stunde', 'Stunden') : plural(minutes, 'Minute', 'Minuten')
  const wait = settings.drain_listener_threshold === 0
    ? `Ein auslaufender Server bleibt ${limit} und wird dann entfernt.`
    : `Ein auslaufender Server bleibt, bis weniger als ${plural(settings.drain_listener_threshold, 'Hörer', 'Hörer')} verbunden ${settings.drain_listener_threshold === 1 ? 'ist' : 'sind'}, längstens ${limit}.`
  const redirect = settings.dns_redirect_duration_hours === 0
    ? 'Sein Name wird danach sofort gelöscht.'
    : `Sein Name zeigt danach ${plural(settings.dns_redirect_duration_hours, 'Stunde', 'Stunden')} auf den Verteiler.`

  return `${wait} ${redirect}`
}

/** Was das Löschen einer Gruppe auslöst: ihre Server mit Hörern. */
export function deleteImpact(group: EdgeGroup, nodes: EdgeNode[]): { servers: EdgeNode[]; listeners: number } {
  const servers = nodes.filter((n) => n.group === group.name && n.state !== 'deprovisioned')

  return { servers, listeners: servers.reduce((sum, n) => sum + (n.listeners ?? 0), 0) }
}
