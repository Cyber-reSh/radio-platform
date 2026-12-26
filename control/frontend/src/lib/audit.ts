import { formatDateTime } from '@/format'
import type { AuditEntry } from '@/types'

/** Lesbare Namen der Vorgänge; unbekannte erscheinen mit ihrem Kürzel. Ein Wächtertest hält die Liste vollständig. */
export const ACTIONS: Record<string, string> = {
  'setup.completed': 'Ersteinrichtung abgeschlossen',
  'auth.login': 'Angemeldet',
  'login_link.created': 'Anmeldelink auf dem Server erzeugt',
  'passkey.added': 'Passkey eingerichtet',
  'passkey.renamed': 'Passkey umbenannt',
  'passkey.removed': 'Passkey entfernt',
  'account.renamed': 'Name geändert',
  'account.sessions_ended': 'Andere Sitzungen beendet',
  'account.locked': 'Konto gesperrt',
  'account.unlocked': 'Konto entsperrt',
  'account.second_factor_reset': 'Zweiter Faktor zurückgesetzt',
  'second_factor.enabled': 'Zweiter Faktor eingeschaltet',
  'second_factor.disabled': 'Zweiter Faktor ausgeschaltet',
  'second_factor.recovery_codes_renewed': 'Wiederherstellungscodes erneuert',
  'password.changed': 'Passwort geändert',
  'password.reset_requested': 'Link zum Zurücksetzen angefordert',
  'password.reset': 'Passwort neu gesetzt',
  'setting.changed': 'Einstellung geändert',
  'setting.reset': 'Einstellung auf Vorgabe gesetzt',
  'invitation.created': 'Eingeladen',
  'invitation.resent': 'Einladung erneut verschickt',
  'invitation.revoked': 'Einladung zurückgezogen',
  'invitation.accepted': 'Einladung angenommen',
  'member.added': 'Ins Team aufgenommen',
  'member.role_changed': 'Rolle geändert',
  'member.removed': 'Aus dem Team entfernt',
  'station.created': 'Sender angelegt',
  'station.updated': 'Sender geändert',
  'station.source_password_changed': 'Quell-Passwort erneuert',
  'station.reserve_password_changed': 'Passwort der Reservequelle erneuert',
  'station.stream_updated': 'Stream geändert',
  'station.fallback_uploaded': 'Ersatzprogramm hochgeladen',
  'station.fallback_removed': 'Ersatzprogramm entfernt',
  'edge.group_created': 'Knotengruppe angelegt',
  'edge.group_updated': 'Knotengruppe geändert',
  'edge.group_deleted': 'Knotengruppe gelöscht',
  'edge.credentials_issued': 'Zugangsdaten für Edge-Server ausgestellt',
  'edge.credentials_revoked': 'Zugangsdaten eines Edge-Servers gelöscht',
  'station.relay_created': 'Senden an fremden Server eingerichtet',
  'station.relay_updated': 'Senden an fremden Server geändert',
  'station.relay_deleted': 'Senden an fremden Server entfernt',
  'station.source_format_mismatch': 'Zuspielung kommt in anderem Format',
  'station.source_format_matches': 'Zuspielung kommt wieder im eingetragenen Format',
  'station.alert_test_sent': 'Test-Alarm verschickt',
  'station.alert_channel_added': 'Kanal für Alarme angelegt',
  'station.alert_channel_updated': 'Kanal für Alarme geändert',
  'station.alert_channel_removed': 'Kanal für Alarme entfernt',
  'station.alert_channel_tested': 'Test-Alarm über einen Kanal verschickt',
  'station.recording_changed': 'Mitschnitt eingestellt',
  'station.schedule_publication_changed': 'Sendeplan für Hörer freigegeben oder abgeschaltet',
  'recording.excerpt_downloaded': 'Ausschnitt aus dem Mitschnitt geholt',
  'station.host_added': 'Eigene Domain hinzugefügt',
  'station.host_checked': 'Eigene Domain geprüft',
  'station.host_updated': 'Eigene Domain geändert',
  'station.host_removed': 'Eigene Domain entfernt',
  'station.alias_added': 'Adresse hinzugefügt',
  'station.alias_removed': 'Adresse entfernt',
  'station.branding_changed': 'Farbe der Mediadaten geändert',
  'station.logo_changed': 'Logo geändert',
  'station.logo_removed': 'Logo entfernt',
  'station.migration_item_added': 'Umzugspunkt hinzugefügt',
  'station.migration_item_updated': 'Umzugspunkt geändert',
  'station.migration_item_removed': 'Umzugspunkt entfernt',
  'player.created': 'Player angelegt',
  'player.updated': 'Player geändert',
  'player.deleted': 'Player gelöscht',
  'video.updated': 'Video geändert',
  'video.key_changed': 'Streamschlüssel für Video erneuert',
  'video.foreign_key_rejected': 'Streamschlüssel eines anderen Senders abgelehnt',
  'programme.show_created': 'Sendung angelegt',
  'programme.show_updated': 'Sendung geändert',
  'programme.show_deleted': 'Sendung gelöscht',
  'programme.exception_added': 'Ausnahme im Programm eingetragen',
  'programme.exception_removed': 'Ausnahme im Programm entfernt',
  'track_details.saved': 'Angaben zu einem Titel nachgetragen',
  'track_details.removed': 'Nachgetragene Angaben zu einem Titel entfernt',
  'report.shared': 'Mediadaten freigegeben',
  'report.share_revoked': 'Freigabe der Mediadaten zurückgenommen',
  'station.report_mail_changed': 'Versand der Mediadaten geändert',
  'station.report_mail_tested': 'Testmail mit Mediadaten angefordert',
  'station.report_recipient_added': 'Empfänger der Mediadaten eingetragen',
  'station.report_recipient_removed': 'Empfänger der Mediadaten entfernt',
  'station.report_recipient_unsubscribed': 'Empfänger hat Mediadaten abbestellt',
  'station.report_recipient_resubscribed': 'Empfänger hat Mediadaten wieder bestellt',
  'stats.version_created': 'Korrektur der Mediadaten gespeichert',
  'ingest.retried': 'Gescheiterte Hörerdaten erneut verarbeitet',
  'sound.applied': 'Klang auf Sendung übernommen',
  'sound.enabled': 'Klangbearbeitung eingeschaltet',
  'sound.disabled': 'Klangbearbeitung ausgeschaltet',
  'sound.switch_planned': 'Umstellung des Klangs geplant',
  'sound.switch_cancelled': 'Geplante Umstellung abgebrochen',
  'sound.switch_expired': 'Geplante Umstellung verfallen',
  'stream_template.created': 'Stream-Format angelegt',
  'stream_template.updated': 'Stream-Format geändert',
}

/** Woran der Vorgang hängt; unbekannte Arten erscheinen mit ihrem Kürzel. Auch diese Liste hält der Wächtertest vollständig. */
export const SUBJECTS: Record<string, string> = {
  station: 'Sender',
  platform: 'Plattform',
  user: 'Konto',
  setting: 'Einstellung',
  show: 'Sendung',
  stream_template: 'Stream-Format',
  ingest: 'Hörerdaten',
  node_group: 'Knotengruppe',
  edge: 'Edge-Server',
}

export function subjectLabel(entry: AuditEntry): string {
  return entry.subject_type ? SUBJECTS[entry.subject_type] ?? entry.subject_type : ''
}

export function actionLabel(action: string): string {
  return ACTIONS[action] ?? action
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

function text(value: unknown): string | null {
  return typeof value === 'string' && value !== '' ? value : null
}

const LOGIN_METHODS: Record<string, string> = { password: 'mit Passwort', passkey: 'mit Passkey', link: 'über einen Anmeldelink' }
const SECOND_FACTORS: Record<string, string> = { code: 'Code aus der App', recovery_code: 'Wiederherstellungscode' }

/** Einzelheiten eines Eintrags in Worten: Domain, Adresse, Name oder E-Mail statt Kennungen. */
export function details(entry: AuditEntry): string {
  const parts: string[] = []
  const data = entry.data ?? {}
  // Kennungen (UUIDs) sagen niemandem etwas; Kürzel von Sendern bleiben.
  if (entry.subject_id && !UUID.test(entry.subject_id)) parts.push(entry.subject_id)
  for (const key of ['host', 'alias', 'label', 'email', 'user', 'name', 'src', 'period']) {
    const value = text(data[key])
    if (value && !parts.includes(value)) parts.push(value)
  }
  const method = text(data.method)
  if (method) parts.push(LOGIN_METHODS[method] ?? method)
  const factor = text(data.second_factor)
  if (factor) parts.push(SECOND_FACTORS[factor] ?? factor)
  const role = text(data.role)
  if (role) parts.push(`Rolle ${role}`)
  if (typeof data.recipients === 'number') parts.push(`${data.recipients} Empfänger`)
  const from = text(data.from)
  const to = text(data.to)
  if (from && to) parts.push(`${formatDateTime(from)} bis ${formatDateTime(to)}`)
  if ('old' in data || 'new' in data) parts.push(`${JSON.stringify(data.old)} → ${JSON.stringify(data.new)}`)
  else if (Array.isArray(data.fields)) parts.push(`Felder: ${(data.fields as string[]).join(', ')}`)

  return parts.join(' · ')
}
