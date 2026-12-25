export type MembershipRole = 'station_admin' | 'station_team' | 'advertiser'

export interface Me {
  id: string
  name: string
  email: string
  is_operator: boolean
  memberships: AccountMembership[]
  second_factor: SecondFactorState
}

export interface AccountMembership { station: string; station_name: string; role: MembershipRole }

/** Zweiter Faktor des eigenen Kontos. `setup_required`: Die Plattform verlangt ihn, und er fehlt noch. */
export interface SecondFactorState { enabled: boolean; recovery_codes_left: number; setup_required: boolean }

/** Konto in der Liste des Betreibers. */
export interface AccountRow {
  id: string
  name: string
  email: string
  is_operator: boolean
  is_self: boolean
  memberships: AccountMembership[]
  created_at: string
  last_login_at: string | null
  locked_at: string | null
  second_factor: boolean
  passkeys: number
}

/** Passkey des eigenen Kontos. */
export interface Passkey { id: string; name: string; created_at: string; last_used_at: string | null }

/** Aufgabe des Servers für einen neuen Passkey (WebAuthn); Bytes stehen als Base64url darin. */
export interface CreationOptionsJson {
  rp: { id: string; name: string }
  user: { id: string; name: string; displayName: string }
  challenge: string
  pubKeyCredParams: { type: 'public-key'; alg: number }[]
  excludeCredentials?: { type: string; id: string }[]
  [key: string]: unknown
}

/** Aufgabe des Servers für die Anmeldung mit einem Passkey. */
export interface RequestOptionsJson {
  challenge: string
  rpId: string
  allowCredentials?: { type: string; id: string }[]
  [key: string]: unknown
}

export interface Meta {
  spam_folder_notice: string
  version: string
  platform_name: string
  platform_host: string
  ingest_host: string
  request_timeout_seconds?: number
  upload_timeout_seconds?: number
}

export interface StationSummary {
  slug: string
  name: string
  enabled: boolean
  source_mode: 'push' | 'pull'
  streams: number
}

export interface StationDetail extends StationSummary {
  source_protocol: 'icecast' | 'shoutcast'
  pull_url: string | null
  source_codec: 'mp3' | 'aac'
  source_bitrate: number
  source_format_mismatch: boolean
  detected_format: string | null
  harbor_port: number
  alert_emails: string[]
  fallback: { name: string; updated_at: string | null } | null
  /** Zweite Quelle für den Ausfall der Zuspielung; „push“ hat einen eigenen Zugang, „pull“ holt die Plattform ab. */
  reserve_mode?: ReserveMode
  reserve_pull_url?: string | null
  /** HLS mit wechselnder Qualität: Schalter des Senders, ob die Plattform es ausliefern kann, Adresse der Hauptliste. */
  hls?: { enabled: boolean; available: boolean; url: string }
}

export type ReserveMode = 'off' | 'push' | 'pull'

export interface StreamUrl { channel: string; label: string; url: string }

export interface StationStream {
  template: string
  name: string
  mount: string
  codec: 'aac' | 'mp3'
  aac_profile: 'lc' | 'he' | 'he_v2' | null
  bitrate: number
  passthrough: boolean
  enabled: boolean
  delivery_mode: 'redirect' | 'proxy'
  url: string
  url_http: string
  playlists: { m3u: string; pls: string }
  legacy: { url: string; m3u: string; pls: string }
  shoutcast: boolean
  shoutcast_urls: ShoutcastUrls | null
  urls: StreamUrl[]
  /** Namen der eingeschalteten Player, die diesen Stream gerade spielen. */
  players?: string[]
}

/** Adressen eines Shoutcast-kompatiblen Streams; sid ist die Stream-Nummer bei Shoutcast. */
export interface ShoutcastUrls {
  sid: number
  stream: string
  stream_http: string
  pls: string
  stats: string
  seven: string
  currentsong: string
  played: string
}

export interface IngestAddress {
  host: string
  port: number
  tls: boolean
}

/** Videokanal eines Senders, wie GET /api/stations/{slug}/video ihn liefert. */
export interface VideoState {
  available: boolean
  unavailable_reason: string | null
  enabled: boolean
  key_set: boolean
  /** Eigene Qualitäten als „Höhe:kbit/s“; null, wenn die der Plattform gelten. */
  ladder: string[] | null
  platform_ladder: string[]
  ingest: { rtmp: { url: string; server: string; stream_key: string }; srt: { url: string } }
  watch_url: string
  page_url: string
  connected: boolean
  connected_at: string | null
  protocol: string | null
  last_rejected: { at: string | null; code: string; message: string } | null
  /** Der Streamschlüssel, nur in der Antwort auf das Erzeugen. */
  key?: string
}

/** Zuschauerzahlen eines Zeitraums, getrennt von der Hörerstatistik. */
export interface VideoStats {
  station: string
  from: string
  to: string
  definitions: { min_session_duration_seconds: number; session_gap_seconds: number }
  totals: { sessions: number; viewers: number; watch_seconds: number; average_duration_seconds: number; peak_concurrent: number }
  qualities: { quality: string; segments: number; share_percent: number }[]
  days: { day: string; sessions: number; viewers: number; watch_seconds: number }[]
}

export interface Connection {
  ingest: IngestAddress
  ingest_legacy: IngestAddress | null
  /** Hat die Plattform einen Eingang ohne TLS, und erlaubt der Sender ihn? */
  ingest_plain_available?: boolean
  ingest_plain_allowed?: boolean
  direct: { host: string; port: number; shoutcast_port: number } | null
  host: string
  port: number
  shoutcast_port: number
  mount: string
  user: string
  password: string
  protocol: 'icecast' | 'shoutcast'
  source_mode: 'push' | 'pull'
  /** Zugang der Reservequelle; Server und Port teilt sie sich mit der Zuspielung. */
  reserve?: { mount: string; user: string; password: string } | null
}

export interface StreamTemplate {
  id: string
  slug: string
  name: string
  codec: 'aac' | 'mp3'
  aac_profile: 'lc' | 'he' | 'he_v2' | null
  bitrate: number
  samplerate: number
  channels: number
  passthrough_when_source_matches: boolean
  sort: number
  add_to_new_stations: boolean
  format_label: string
}

export interface Member {
  user_id: string
  name: string
  email: string
  role: MembershipRole
  role_label: string
  last_login_at: string | null
}

/** Einladung, die noch niemand angenommen hat. */
export interface OpenInvitation {
  id: string
  email: string
  role: string
  role_label: string
  invited_by: string | null
  created_at: string
  expires_at: string
  expired: boolean
}

export interface Setting {
  key: string
  label: string
  type: 'int' | 'string' | 'bool' | 'list'
  default: unknown
  value: unknown
  is_default: boolean
  description: string
  min: number | null
  max: number | null
  unit: string | null
  allowed: string[] | number[] | null
  item_hint: string | null
}

export interface AuditEntry {
  id: string
  actor: string | null
  action: string
  subject_type: string | null
  subject_id: string | null
  data: Record<string, unknown>
  created_at: string
}

export type State = 'ok' | 'warn' | 'error' | 'off'

export type EncoderState = 'running' | 'restarting' | 'stopped' | 'unknown'

export type AlertKind = 'source_down' | 'source_back' | 'source_rejected' | 'source_silent' | 'sound_back' | 'host_missing' | 'encoder_fallback' | 'encoder_current'

/** Was die Hörer gerade hören: Zuspielung, Reservequelle oder Ersatzprogramm (ohne Datei Stille). */
export type OnAir = 'main' | 'reserve' | 'fallback'

export interface LiveSnapshot {
  listeners: Record<string, number>
  listeners_total: number
  peak_today: number
  source_connected: boolean
  /** Die Quelle ist verbunden und sendet nur Stille. */
  source_silent?: boolean
  on_air?: OnAir
  reserve_state?: 'off' | 'disconnected' | 'silent' | 'ready'
  /** Woran die aktuellen Einstellungen scheitern, solange der Encoder mit der vorherigen Fassung läuft. */
  encoder_fallback?: string | null
  current_title: string | null
  /** Cover des laufenden Titels; fehlt, solange keins gefunden ist. */
  current_cover_url?: string | null
  detected_format: string | null
  source_format_mismatch: boolean
  encoder_state: EncoderState
  encoder_restarts: number
  updated_at: string | null
  /** Fehler im Datenstrom der Quelle in den letzten stream_error_hours Stunden. */
  stream_errors?: number
  stream_error_hours?: number
  last_stream_error_at?: string | null
  /** Abgelehnte Anmeldungen der Zuspielung in den letzten rejected_login_hours Stunden. */
  rejected_logins?: number
  rejected_login_hours?: number
  last_rejected_at?: string | null
  last_rejected_address?: string | null
}

export interface LiveResponse {
  live: LiveSnapshot | null
  streams: { template: string; name: string; listeners: number }[]
  refresh_seconds: number
  stale_after_seconds: number
}

export interface OverviewStation {
  slug: string
  name: string
  enabled: boolean
  streams: number
  state: State
  problems: string[]
  stale: boolean
  listeners_total: number | null
  peak_today: number | null
  source_connected: boolean | null
  on_air?: OnAir | null
  encoder_state: EncoderState | null
  current_title: string | null
  /** Cover des laufenden Titels; fehlt, solange keins gefunden ist. */
  current_cover_url?: string | null
  updated_at: string | null
  last_alert: { kind: AlertKind; sent_at: string } | null
}

export interface OverviewResponse {
  stations: OverviewStation[]
  totals: { stations: number; enabled: number; disturbed: number; listeners: number }
  /** Tägliche Sicherung auf einem anderen Server; null für Konten ohne Betreiber-Rechte. */
  backup: { state: 'ok' | 'warn' | 'error'; label: string; message: string } | null
  /** Mitschnitt aller Sender; null für Konten ohne Betreiber-Rechte und solange kein Sender mitschneidet. */
  recording?: { state: 'ok' | 'error'; label: string; message: string } | null
  /** Weg der Hörerdaten vom Zugriffsprotokoll in die Statistik; null für Konten ohne Betreiber-Rechte. */
  ingest: {
    state: 'ok' | 'warn' | 'error'
    label: string
    message: string
    nodes: { name: string; state: 'ok' | 'warn' | 'error'; last_received_at: string | null }[]
    /** Lieferungen, die ein neuer Versuch verarbeiten könnte. */
    retryable: number
  } | null
  refresh_seconds: number
  stale_after_seconds: number
}

export interface RelayOutput {
  id: string
  stream: string
  protocol: 'icecast' | 'shoutcast'
  host: string
  port: number
  mount: string | null
  username: string | null
  label: string | null
  enabled: boolean
}

export type AlertChannelType = 'ntfy' | 'telegram' | 'webhook'

export interface AlertChannel {
  id: string
  type: AlertChannelType
  label: string | null
  target: string
  enabled: boolean
  last_delivered_at: string | null
  last_failed_at: string | null
  last_error: string | null
}

export type TlsMethod = 'http' | 'dns-alias'

export interface DnsRecord {
  name: string
  type: string
  value: string
}

export interface CustomHost {
  id: string
  host: string
  dns_ok: boolean | null
  dns_message: string | null
  /** So viele Prüfungen in Folge fehlte ein Eintrag; die Domain ist noch erreichbar, solange sie „ready“ ist. */
  dns_misses?: number
  dns_checked_at: string | null
  tls_method: TlsMethod
  tls_ok: boolean | null
  tls_message: string | null
  /** Hat der Sender den Besitz der Domain mit dem TXT-Eintrag belegt? Vorher wird sie nicht geroutet. */
  ownership_ok?: boolean | null
  ownership_message?: string | null
  ready: boolean
  records: DnsRecord[]
  /** Namen der eingeschalteten Player, die über diese Domain laufen. */
  players?: string[]
}

export type StatusFormat = 'shoutcast-7' | 'shoutcast-stats' | 'currentsong' | 'icecast-json' | 'played-html'

export interface HostAlias {
  id: string
  host: string | null
  port: number | null
  path: string
  target_kind: 'stream' | 'status'
  stream: string | null
  status_format: StatusFormat | null
}

export interface HostsResponse {
  hosts: CustomHost[]
  aliases: HostAlias[]
  legacy_ports: number[]
  platform_host: string
  platform_ips: string[]
  status_formats: StatusFormat[]
  tls_methods: TlsMethod[]
}

export interface MigrationItem {
  id: string
  label: string
  url: string | null
  kind: string
  kind_label: string
  note: string | null
  switched: boolean
  switched_at: string | null
}

export interface MigrationResponse {
  items: MigrationItem[]
  kinds: { key: string; label: string }[]
  summary: { total: number; switched: number }
}

/** Player zum Einbetten (Reiter „Player“). Die Optionen teilt er mit der Player-Datei. */
export type { PlayerOptions } from './player/types'

export interface PlayerWidget {
  id: string
  name: string
  src: string
  enabled: boolean
  options: import('./player/types').PlayerOptions
  created_at: string
  updated_at: string
}

export interface PlayersResponse {
  players: PlayerWidget[]
  defaults: import('./player/types').PlayerOptions
  limits: { max_per_station: number; history_max: number }
  embed: { base_url: string; hosts: string[]; version: string; integrity: string | null }
}

/** Knotengruppe der Edge-Server mit dem Stand, den eas zuletzt gemeldet hat. */
export interface EdgeGroup {
  name: string
  capacity_tx_mbit: number
  capacity_rx_mbit: number
  scale_up_percent: number
  scale_down_percent: number
  min_active: number
  max_nodes: number
  min_spare: number
  max_spare: number
  server_type: string
  location: string
  status: { provisioning: number; ready: number; active: number; draining: number; usage_percent: number | null; message: string | null } | null
}

export interface EdgeNode {
  hostname: string
  group: string
  state: 'provisioning' | 'ready' | 'active' | 'draining' | 'deprovisioning' | 'deprovisioned'
  since: string | null
  addresses: string[]
  tx_bps: number | null
  rx_bps: number | null
  listeners: number | null
  message: string | null
  reported: boolean
  credentials: 'valid' | 'revoked' | 'none'
}

export interface EdgeSync { state: 'ok' | 'failed' | 'off' | 'pending'; message: string | null; written_at: string | null }

export interface EdgeOverview {
  groups: EdgeGroup[]
  nodes: EdgeNode[]
  problems: string[]
  eas: { state: 'ok' | 'stale' | 'never' | 'off'; last_report_at: string | null; message: string | null }
  sync: EdgeSync
  /** Zertifikat für die Adressen der Edge-Server; ohne gültiges Zertifikat wird kein neuer Server bereit. */
  certificate: { state: 'ok' | 'missing' | 'unreadable' | 'expiring' | 'expired'; not_after: string | null; message: string | null }
  settings: { drain_listener_threshold: number; drain_max_duration_minutes: number; dns_redirect_duration_hours: number }
  refresh_seconds: number
}
