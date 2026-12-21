import { afterEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError, errorMessage, setUnauthorizedHandler } from '../src/api'

function respond(status: number, body: string, contentType: string): void {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(body, { status, headers: { 'Content-Type': contentType } })))
}

afterEach(() => {
  vi.unstubAllGlobals()
  setUnauthorizedHandler(null)
})

describe('api', () => {
  it('übersetzt eine HTML-Fehlerseite in eine deutsche Meldung', async () => {
    respond(502, '<html><body>Bad Gateway</body></html>', 'text/html')
    const error = await api('GET', '/api/me').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).message).toContain('Server')
    expect((error as ApiError).message).toContain('Status 502')
    expect((error as ApiError).message).toContain('noch einmal')
  })

  it('übersetzt eine Zeitüberschreitung', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise((_resolve, reject) => {
      init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
    })))
    const error = await api('GET', '/api/me', undefined, { timeoutMs: 10 }).catch((e: unknown) => e)
    expect((error as ApiError).code).toBe('timeout')
    expect((error as ApiError).message).toContain('antwortet nicht')
  })

  it('übersetzt einen Netzwerkfehler', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch') }))
    const error = await api('GET', '/api/me').catch((e: unknown) => e)
    expect((error as ApiError).code).toBe('network')
    expect((error as ApiError).message).toContain('Internetverbindung')
  })

  it('übernimmt die Meldung aus {"error":{…}}', async () => {
    respond(422, JSON.stringify({ error: { code: 'invalid_input', message: 'Bitte gib „Name“ an.', fields: { name: 'Bitte gib „Name“ an.' } } }), 'application/json')
    const error = (await api('POST', '/api/stations', { name: '' }).catch((e: unknown) => e)) as ApiError
    expect(error.status).toBe(422)
    expect(error.code).toBe('invalid_input')
    expect(error.message).toBe('Bitte gib „Name“ an.')
    expect(error.fields).toEqual({ name: 'Bitte gib „Name“ an.' })
  })

  it('nennt die Fehlerkennung nur einmal, wenn der Server sie schon im Text hat', () => {
    const text = 'Etwas ist auf dem Server schiefgelaufen. Melde dich mit der Fehlerkennung 838f6b74.'
    expect(errorMessage(new ApiError(500, 'internal_error', text, {}, '838f6b74'))).toBe(text)
  })

  it('hängt die Fehlerkennung an die Meldung', async () => {
    respond(500, JSON.stringify({ error: { code: 'internal_error', message: 'Auf dem Server ist ein Fehler aufgetreten.', error_id: 'ab12cd' } }), 'application/json')
    const error = await api('GET', '/api/stations').catch((e: unknown) => e)
    expect(errorMessage(error)).toBe('Auf dem Server ist ein Fehler aufgetreten. (Fehlerkennung ab12cd)')
  })

  it('meldet abgelaufene Sitzungen, außer bei erlaubtem 401', async () => {
    const handler = vi.fn()
    setUnauthorizedHandler(handler)
    respond(401, JSON.stringify({ error: { code: 'not_logged_in', message: 'Bitte melde dich an.' } }), 'application/json')
    await api('GET', '/api/me', undefined, { allowUnauthorized: true }).catch(() => null)
    expect(handler).not.toHaveBeenCalled()
    await api('GET', '/api/stations').catch(() => null)
    expect(handler).toHaveBeenCalledOnce()
  })

  it('schickt JSON mit passendem Kopf', async () => {
    const fetchMock = vi.fn(async () => new Response('{"ok":true}', { status: 200, headers: { 'Content-Type': 'application/json' } }))
    vi.stubGlobal('fetch', fetchMock)
    await api('POST', '/api/login', { email: 'a@example.org' })
    const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit]
    expect(init.body).toBe('{"email":"a@example.org"}')
    expect((init.headers as Record<string, string>)['Content-Type']).toBe('application/json')
  })

  it('Fehler im eigenen Code bekommen eine lesbare Meldung', () => {
    expect(errorMessage(new TypeError('x is undefined'))).toContain('Lade die Seite neu')
  })
})

describe('Wartezeiten aus den Einstellungen', () => {
  it('nutzt die Zeiten der Plattform und fällt ohne Angabe auf die Vorgaben zurück', async () => {
    const { setTimeouts, uploadTimeout, DEFAULT_UPLOAD_TIMEOUT_MS } = await import('../src/api')
    setTimeouts(45, 900)
    expect(uploadTimeout()).toBe(900_000)
    vi.useFakeTimers()
    vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise((_resolve, reject) => {
      init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
    })))
    const pending = api('GET', '/api/me').catch((e: unknown) => e)
    await vi.advanceTimersByTimeAsync(44_000)
    let settled = false
    void pending.then(() => { settled = true })
    await vi.advanceTimersByTimeAsync(0)
    expect(settled).toBe(false)
    await vi.advanceTimersByTimeAsync(1_500)
    expect(((await pending) as ApiError).code).toBe('timeout')
    vi.useRealTimers()
    setTimeouts(undefined, undefined)
    expect(uploadTimeout()).toBe(DEFAULT_UPLOAD_TIMEOUT_MS)
  })
})
