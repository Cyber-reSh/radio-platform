/** Einheiten der Einstellungen in Sekunden, von klein nach groß. */
const UNITS = [
  { unit: 'Sekunden', seconds: 1, one: 'Sekunde', many: 'Sekunden' },
  { unit: 'Minuten', seconds: 60, one: 'Minute', many: 'Minuten' },
  { unit: 'Stunden', seconds: 3600, one: 'Stunde', many: 'Stunden' },
  { unit: 'Tage', seconds: 86400, one: 'Tag', many: 'Tage' },
] as const

const number = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 })

/**
 * Lesehilfe für Zeiträume: 900 Sekunden ergibt „15 Minuten“, 168 Stunden „7 Tage“.
 * Liefert null, wenn der Wert schon in der passenden Einheit steht oder keine Zeitangabe ist.
 */
export function durationHint(value: unknown, unit: string | null): string | null {
  const from = UNITS.find((u) => u.unit === unit)
  if (!from || typeof value !== 'number' || !Number.isFinite(value) || value <= 0) return null
  const seconds = value * from.seconds
  const target = [...UNITS].reverse().find((u) => u.seconds > from.seconds && seconds >= u.seconds)
  if (!target) return null
  const amount = seconds / target.seconds
  const exact = Number.isInteger(amount)
  const text = `${number.format(amount)} ${amount === 1 ? target.one : target.many}`

  return exact ? text : `etwa ${text}`
}
