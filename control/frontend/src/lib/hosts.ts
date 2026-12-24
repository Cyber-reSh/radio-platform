import type { CustomHost, HostAlias, State, StatusFormat, TlsMethod } from '@/types'

export const statusFormatLabels: Record<StatusFormat, string> = {
  'shoutcast-7': 'Shoutcast-Status (7.html)',
  'shoutcast-stats': 'Shoutcast-Status (stats, XML)',
  currentsong: 'Aktueller Titel (currentsong)',
  'icecast-json': 'Icecast-Status (status-json.xsl)',
  'played-html': 'Zuletzt gespielt (played.html)',
}

/** Die Domain ist erreichbar, ihr Eintrag fehlte aber bei den letzten Prüfungen; bald geht sie vom Netz. */
export function leaving(host: CustomHost): boolean {
  return host.ready && (host.dns_misses ?? 0) > 0
}

/** Ein fehlender DNS-Eintrag ist der Normalfall nach dem Eintragen: Die Domain wartet, bis der Anbieter den CNAME setzt. */
export function dnsState(host: CustomHost): State {
  if (host.dns_ok === null) return 'off'
  return host.ready && !leaving(host) ? 'ok' : 'warn'
}

export function dnsLabel(host: CustomHost): string {
  if (host.dns_ok === null) return 'DNS noch nicht geprüft'
  if (host.ownership_ok === false) return 'Wartet auf den Besitznachweis (TXT-Eintrag)'
  if (!host.dns_ok) return 'Wartet auf DNS'
  if (leaving(host)) return 'Eintrag fehlt, Domain noch erreichbar'
  return host.ready ? 'DNS zeigt auf die Plattform' : 'Wartet auf den Eintrag für das Zertifikat'
}

/** Meldung der Prüfung, die als Nächstes zu erledigen ist: Besitznachweis, dann DNS, dann Zertifikat. */
export function nextHostMessage(host: CustomHost): string {
  if (host.ownership_ok === false) return host.ownership_message ?? ''
  return (host.dns_ok ? host.tls_message : host.dns_message) ?? ''
}

export const tlsMethodLabels: Record<TlsMethod, string> = {
  http: 'Über HTTP (Port 80)',
  'dns-alias': 'Über DNS-Alias (_acme-challenge)',
}

/** Schreibweise wie in der API-Meldung: Domain, Port und Pfad, * für „jede Domain“. */
export function aliasAddress(alias: HostAlias): string {
  return `${alias.host ?? '*'}${alias.port !== null ? `:${alias.port}` : ''}${alias.path}`
}

/** Zerlegt Domain oder Adresse in Teile, nach denen umbrochen werden darf: nach „.“, „:“ und „/“. */
export function breakParts(text: string): string[] {
  return text.split(/(?<=[.:/])/).filter((part) => part !== '')
}
