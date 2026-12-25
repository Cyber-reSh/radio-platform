/**
 * Zugang zur API. Jeder Fehler kommt als ApiError mit einer deutschen Meldung an, die Ursache und nächsten Schritt nennt:
 * Meldungen der API werden übernommen, alles andere (HTML-Fehlerseiten, Zeitüberschreitung, Netzwerkfehler) übersetzt.
 */

/** Wartezeiten, bis eine Anfrage als „antwortet nicht“ gilt. Die Vorgaben gelten, bis /api/meta die Einstellungen der Plattform liefert. */
export const DEFAULT_TIMEOUT_MS = 20_000
export const DEFAULT_UPLOAD_TIMEOUT_MS = 300_000

let requestTimeoutMs = DEFAULT_TIMEOUT_MS
let uploadTimeoutMs = DEFAULT_UPLOAD_TIMEOUT_MS

/** Übernimmt die Wartezeiten aus den Einstellungen der Plattform (Sekunden). */
export function setTimeouts(requestSeconds: number | undefined, uploadSeconds: number | undefined): void {
  requestTimeoutMs = requestSeconds && requestSeconds > 0 ? requestSeconds * 1000 : DEFAULT_TIMEOUT_MS
  uploadTimeoutMs = uploadSeconds && uploadSeconds > 0 ? uploadSeconds * 1000 : DEFAULT_UPLOAD_TIMEOUT_MS
}

export function uploadTimeout(): number {
  return uploadTimeoutMs
}

export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly fields: Record<string, string>
  readonly errorId: string | null

  constructor(status: number, code: string, message: string, fields: Record<string, string> = {}, errorId: string | null = null) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.fields = fields
    this.errorId = errorId
  }
}

type UnauthorizedHandler = (error: ApiError) => void
let onUnauthorized: UnauthorizedHandler | null = null

/** Wird aufgerufen, wenn die Sitzung abgelaufen ist (401 außerhalb der Anmeldung). */
export function setUnauthorizedHandler(handler: UnauthorizedHandler | null): void {
  onUnauthorized = handler
}

let onSecondFactorMissing: (() => void) | null = null

/** Wird aufgerufen, wenn die Plattform erst nach dem Einrichten eines zweiten Faktors weitere Seiten freigibt. */
export function setSecondFactorHandler(handler: (() => void) | null): void {
  onSecondFactorMissing = handler
}

interface ApiErrorBody {
  error?: { code?: string; message?: string; fields?: Record<string, string>; error_id?: string }
}

function statusMessage(status: number): string {
  if (status === 502 || status === 503 || status === 504) {
    return `Der Server ist gerade nicht erreichbar (Status ${status}). Versuch es in ein paar Minuten noch einmal.`
  }
  if (status === 413) return 'Die Datei oder Anfrage ist zu groß. Wähle eine kleinere Datei.'
  if (status === 429) return 'Zu viele Anfragen in kurzer Zeit. Warte einen Moment und versuch es dann noch einmal.'
  if (status === 404) return 'Diese Adresse gibt es nicht. Lade die Seite neu oder geh zurück zur Übersicht.'
  if (status === 403) return 'Dafür fehlen dir die Rechte. Frag den Betreiber der Plattform.'
  if (status === 401) return 'Du bist nicht mehr angemeldet. Melde dich bitte neu an.'
  if (status >= 500) return `Auf dem Server ist ein Fehler aufgetreten (Status ${status}). Versuch es später noch einmal; bleibt er, melde dich beim Betreiber.`

  return `Die Anfrage wurde abgelehnt (Status ${status}). Prüfe die Eingaben und versuch es noch einmal.`
}

export interface ApiOptions {
  timeoutMs?: number
  /** Bei 401 nicht zur Anmeldung leiten (Anmelde- und Sitzungsabfragen). */
  allowUnauthorized?: boolean
  /** Weitere Kopfzeilen, etwa das Token eines Links. */
  headers?: Record<string, string>
}

/** Fehler einer Antwort, die eine Datei liefern sollte: die Meldung der API, sonst eine passende zum Statuscode. */
export async function apiFailure(response: Response): Promise<ApiError> {
  const isJson = (response.headers.get('Content-Type') ?? '').includes('json')
  const payload = isJson ? ((await response.json().catch(() => null)) as ApiErrorBody | null)?.error : undefined

  return new ApiError(response.status, payload?.code ?? `http_${response.status}`, payload?.message ?? statusMessage(response.status))
}

/** Lädt eine Datei mit eigenen Kopfzeilen als Blob, etwa PDF oder Logo hinter dem Token eines Links. */
export async function apiBlob(path: string, headers: Record<string, string> = {}): Promise<Blob> {
  let response: Response
  try {
    response = await fetch(path, { credentials: 'same-origin', headers })
  } catch {
    throw new ApiError(0, 'network', 'Keine Verbindung zum Server. Prüfe deine Internetverbindung und versuch es noch einmal.')
  }
  if (!response.ok) throw await apiFailure(response)

  return response.blob()
}

export async function api<T>(method: string, path: string, body?: unknown, options: ApiOptions = {}): Promise<T> {
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), options.timeoutMs ?? requestTimeoutMs)
  let response: Response
  try {
    const init: RequestInit = {
      method,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', ...options.headers },
      signal: controller.signal,
    }
    if (body instanceof FormData) {
      init.body = body
    } else if (body !== undefined) {
      init.body = JSON.stringify(body)
      init.headers = { ...init.headers, 'Content-Type': 'application/json' }
    }
    response = await fetch(path, init)
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      throw new ApiError(0, 'timeout', 'Der Server antwortet nicht. Prüfe deine Verbindung und versuch es in einer Minute noch einmal.')
    }
    throw new ApiError(0, 'network', 'Keine Verbindung zum Server. Prüfe deine Internetverbindung und versuch es noch einmal.')
  } finally {
    clearTimeout(timer)
  }

  if (response.status === 204) return undefined as T

  const isJson = (response.headers.get('Content-Type') ?? '').includes('json')
  const data: unknown = isJson ? await response.json().catch(() => null) : null

  if (response.ok) {
    if (!isJson) throw new ApiError(response.status, 'unexpected_response', 'Der Server hat unerwartet geantwortet. Lade die Seite neu.')
    return data as T
  }

  const payload = (data as ApiErrorBody | null)?.error
  const error = new ApiError(
    response.status,
    payload?.code ?? `http_${response.status}`,
    payload?.message ?? statusMessage(response.status),
    payload?.fields ?? {},
    payload?.error_id ?? null,
  )
  if (response.status === 401 && !options.allowUnauthorized && onUnauthorized) onUnauthorized(error)
  if (error.code === 'second_factor_setup_required') onSecondFactorMissing?.()
  throw error
}

/** Lesbare Meldung zu beliebigen Fehlern, auch zu Fehlern im eigenen Code. */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    // Der Server nennt die Kennung bei 500 schon im Text; dann nicht noch einmal anhängen.
    if (!error.errorId || error.message.includes(error.errorId)) return error.message
    return `${error.message} (Fehlerkennung ${error.errorId})`
  }

  return 'In der Oberfläche ist ein Fehler aufgetreten. Lade die Seite neu; bleibt er, melde dich beim Betreiber.'
}
