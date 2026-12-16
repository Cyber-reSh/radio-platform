/**
 * Reiter der Senderseite bis Version 0.2 und wohin sie heute führen. Lesezeichen und verschickte Links bleiben so gültig.
 */
export const LEGACY_STATION_TABS: Record<string, string> = {
  live: '',
  domains: 'addresses',
  migration: 'addresses',
  relays: 'streams',
}

/** Neue Adresse für einen alten Reiter, sonst null. */
export function legacyStationTabPath(slug: string, tab: string): string | null {
  if (!(tab in LEGACY_STATION_TABS)) return null
  const target = LEGACY_STATION_TABS[tab]

  return `/stations/${slug}${target ? `/${target}` : ''}`
}
