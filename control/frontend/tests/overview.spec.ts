import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import HomeView from '../src/views/HomeView.vue'
import { alertText, overview, sortStations, stateLabel, subscribeOverview, summaryLine } from '../src/lib/overview'
import { startPolling } from '../src/lib/polling'
import { session } from '../src/session'
import type { OverviewResponse, OverviewStation } from '../src/types'

enableAutoUnmount(afterEach)

function station(overrides: Partial<OverviewStation> = {}): OverviewStation {
  return {
    slug: 'visador',
    name: 'Visador Radio',
    enabled: true,
    streams: 3,
    state: 'ok',
    problems: [],
    stale: false,
    listeners_total: 42,
    peak_today: 50,
    source_connected: true,
    encoder_state: 'running',
    current_title: 'Mötley Crüe - Dr. Feelgood',
    updated_at: new Date().toISOString(),
    last_alert: null,
    ...overrides,
  }
}

function response(stations: OverviewStation[], disturbed = 0): OverviewResponse {
  return {
    stations,
    totals: { stations: stations.length, enabled: stations.filter((s) => s.enabled).length, disturbed, listeners: 42 },
    backup: null,
    ingest: null,
    refresh_seconds: 10,
    stale_after_seconds: 30,
  }
}

function respond(body: OverviewResponse) {
  const fetchMock = vi.fn(async () => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }))
  vi.stubGlobal('fetch', fetchMock)

  return fetchMock
}

async function mountHome() {
  session.user = { id: '1', name: 'Mia', email: 'mia@example.org', is_operator: true, memberships: [], second_factor: { enabled: false, recovery_codes_left: 0, setup_required: false } }
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: HomeView }, { path: '/stations/:slug', component: { template: '<p/>' } }, { path: '/stations', component: { template: '<p/>' } }] })
  await router.push('/')
  const wrapper = mount(HomeView, { global: { plugins: [router] } })
  await flushPromises()

  return wrapper
}

describe('Leitstand', () => {
  it('zeigt Betreibern den Stand der Sicherung', async () => {
    respond({ ...response([station()]), backup: { state: 'error', label: 'überfällig', message: 'Die letzte gelungene Sicherung ist vom 20.12.2026 um 03:15 Uhr.' } })
    const panel = (await mountHome()).get('[data-testid="overview-backup"]')
    expect(panel.text()).toContain('überfällig')
    expect(panel.text()).toContain('20.12.2026 um 03:15 Uhr')
    expect(panel.find('.rp-status--error').exists()).toBe(true)
  })

  it('zeigt Betreibern einen gestörten Mitschnitt', async () => {
    respond({ ...response([station()]), recording: { state: 'error', label: 'Mitschnitt steht', message: 'Bei Visador Radio kommt seit 14:05 Uhr kein Ton an.' } })
    const panel = (await mountHome()).get('[data-testid="overview-recording"]')
    expect(panel.text()).toContain('Mitschnitt steht')
    expect(panel.text()).toContain('seit 14:05 Uhr')
    expect(panel.find('.rp-status--error').exists()).toBe(true)
  })

  it('zeigt Betreibern je Knoten den letzten Empfang der Hörerdaten', async () => {
    const nodes = [
      { name: 'origin', state: 'ok' as const, last_received_at: '2026-12-24T11:58:00+00:00' },
      { name: 'edge-1', state: 'warn' as const, last_received_at: null },
    ]
    respond({ ...response([station()]), ingest: { state: 'warn', label: 'Knoten liefert nicht', message: 'Vom Knoten „edge-1“ kommt nichts an.', nodes, retryable: 0 } })
    const panel = (await mountHome()).get('[data-testid="overview-ingest"]')
    expect(panel.text()).toContain('Vom Knoten „edge-1“ kommt nichts an.')
    const rows = panel.findAll('[data-testid="ingest-node"]').map((row) => row.text())
    expect(rows[0]).toMatch(/origin.*24\.12\./)
    expect(rows[1]).toMatch(/edge-1.*noch nie/)
    expect(panel.find('button').exists()).toBe(false)
  })

  it('startet für gescheiterte Lieferungen einen neuen Versuch und meldet das Ergebnis', async () => {
    const body = { ...response([station()]), ingest: { state: 'warn' as const, label: 'Lieferung gescheitert', message: '2 Lieferungen mit 40 Zeilen ließen sich nicht verarbeiten.', nodes: [], retryable: 2 } }
    const fetchMock = respond(body)
    const panel = (await mountHome()).get('[data-testid="overview-ingest"]')
    fetchMock.mockImplementationOnce(async () => new Response(JSON.stringify({ queued: 2 }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    await panel.get('button').trigger('click')
    await flushPromises()
    const call = fetchMock.mock.calls.map((args) => args as unknown as [string, RequestInit]).find(([url]) => url === '/api/stats/ingest/retry')
    expect(call?.[1].method).toBe('POST')
    expect(panel.text()).toContain('2 Lieferungen warten jetzt auf ihre Verarbeitung.')
  })

  it('zeigt den Grund, wenn der neue Versuch scheitert', async () => {
    const fetchMock = respond({ ...response([station()]), ingest: { state: 'warn', label: 'Lieferung gescheitert', message: 'x', nodes: [], retryable: 1 } })
    const panel = (await mountHome()).get('[data-testid="overview-ingest"]')
    fetchMock.mockImplementationOnce(async () => new Response(JSON.stringify({ error: { code: 'forbidden', message: 'Das darf nur der Betrieb der Plattform.' } }), { status: 403, headers: { 'Content-Type': 'application/json' } }))
    await panel.get('button').trigger('click')
    await flushPromises()
    expect(panel.text()).toContain('Das darf nur der Betrieb der Plattform.')
  })

  it('lässt die Sicherung weg, wenn das Konto sie nicht sehen darf', async () => {
    respond(response([station()]))
    expect((await mountHome()).find('[data-testid="overview-backup"]').exists()).toBe(false)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  it('sortiert Störungen vor Hinweisen, laufenden und ausgeschalteten Sendern', () => {
    const sorted = sortStations([
      station({ slug: 'a', name: 'Alpha', state: 'off' }),
      station({ slug: 'b', name: 'Beta', state: 'ok' }),
      station({ slug: 'c', name: 'Cäsar', state: 'error' }),
      station({ slug: 'd', name: 'Delta', state: 'warn' }),
      station({ slug: 'e', name: 'Echo', state: 'error' }),
    ])
    expect(sorted.map((s) => s.slug)).toEqual(['c', 'e', 'd', 'b', 'a'])
  })

  it('fasst den Stand in einem Satz zusammen', () => {
    expect(summaryLine([])).toBe('Sobald ein Sender angelegt ist, siehst du hier, ob er läuft.')
    expect(summaryLine([station({ state: 'off', enabled: false })])).toBe('Der Sender ist ausgeschaltet.')
    expect(summaryLine([station()])).toBe('Der Sender läuft.')
    expect(summaryLine([station(), station({ slug: 'x' }), station({ slug: 'y', state: 'off' })])).toBe('Alle 2 Sender laufen.')
    expect(summaryLine([station({ state: 'error' }), station({ slug: 'x' }), station({ slug: 'y' })])).toBe('1 von 3 Sendern hat eine Störung.')
    expect(summaryLine([station({ state: 'error' }), station({ slug: 'x', state: 'error' })])).toBe('2 von 2 Sendern haben eine Störung.')
    expect(summaryLine([station({ state: 'warn' }), station({ slug: 'x' })])).toBe('Bei 1 von 2 Sendern gibt es einen Hinweis.')
    expect(summaryLine([station({ state: 'error' })])).toBe('Der Sender hat eine Störung.')
  })

  it('beschriftet Zustand und letzten Alarm in Worten', () => {
    expect(stateLabel(station())).toBe('läuft')
    expect(stateLabel(station({ state: 'error', problems: ['Quelle getrennt', 'Encoder gestoppt'] }))).toBe('Quelle getrennt, Encoder gestoppt')
    expect(stateLabel(station({ state: 'off', enabled: false }))).toBe('ausgeschaltet')
    expect(alertText(null)).toBe('–')
    expect(alertText({ kind: 'source_down', sent_at: '2026-12-16T07:12:00+01:00' })).toMatch(/^Alarm · 16\.12\., \d{2}:\d{2}$/)
    expect(alertText({ kind: 'source_back', sent_at: '2026-12-16T07:20:00+01:00' })).toMatch(/^Entwarnung · /)
    expect(alertText({ kind: 'source_silent', sent_at: '2026-12-16T07:20:00+01:00' })).toMatch(/^Alarm, nur Stille · /)
    expect(alertText({ kind: 'sound_back', sent_at: '2026-12-16T07:20:00+01:00' })).toMatch(/^Entwarnung · /)
    expect(alertText({ kind: 'source_rejected', sent_at: '2026-12-16T07:20:00+01:00' })).toMatch(/^Warnung, Anmeldungen abgelehnt · /)
  })

  it('zeigt Hörer, Störungen und Sender mit Zustand, Störungen oben und getönt', async () => {
    respond(response([station(), station({ slug: 'luebeck', name: 'Radio Lübeck', state: 'error', problems: ['Quelle getrennt'], listeners_total: 0 })], 1))
    const wrapper = await mountHome()
    expect(wrapper.get('[data-testid="kpi-listeners"]').text()).toBe('42')
    expect(wrapper.get('[data-testid="kpi-disturbed"]').text()).toBe('1')
    expect(wrapper.text()).toContain('Moin Mia. 1 von 2 Sendern hat eine Störung.')
    const rows = wrapper.findAll('[data-testid="overview-table"] tbody tr')
    expect(rows[0]!.text()).toContain('Radio Lübeck')
    expect(rows[0]!.classes()).toContain('rp-row--bad')
    expect(rows[0]!.find('.rp-status--error').text()).toContain('Quelle getrennt')
    expect(rows[1]!.text()).toContain('Mötley Crüe - Dr. Feelgood')
    expect(wrapper.get('[data-testid="overview-stand"]').text()).toContain('neu alle 10 Sekunden')
  })

  it('zeigt neben dem laufenden Titel das Cover und ohne Titel nur einen Strich', async () => {
    respond(response([
      station({ current_cover_url: 'https://is1.example/b/600x600bb.jpg' }),
      station({ slug: 'wismar', name: 'wismar.fm' }),
      station({ slug: 'radi8', name: 'radi8', current_title: null }),
    ]))
    const rows = (await mountHome()).findAll('[data-testid="overview-table"] tbody tr')
    const row = (name: string) => rows.find((r) => r.text().includes(name))!
    expect(row('Visador Radio').get('[data-testid="cover"]').attributes('src')).toBe('https://is1.example/b/600x600bb.jpg')
    expect(row('wismar.fm').find('[data-testid="cover-placeholder"]').exists()).toBe(true)
    expect(row('radi8').find('.rp-cover').exists()).toBe(false)
  })

  it('zeigt einen Fehler mit Ursache, wenn der Leitstand nicht lädt', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch') }))
    const wrapper = await mountHome()
    expect(wrapper.text()).toContain('Der Leitstand ist nicht aktuell')
    expect(wrapper.find('[data-testid="overview-table"]').exists()).toBe(false)
  })

  it('fragt für mehrere Leser nur einmal ab und hört mit dem letzten auf', async () => {
    vi.useFakeTimers()
    const fetchMock = respond(response([station()]))
    const first = subscribeOverview()
    const second = subscribeOverview()
    await vi.advanceTimersByTimeAsync(0)
    expect(fetchMock).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(10_000)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    first()
    first()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(fetchMock).toHaveBeenCalledTimes(3)
    second()
    expect(overview.data).toBeNull()
    await vi.advanceTimersByTimeAsync(30_000)
    expect(fetchMock).toHaveBeenCalledTimes(3)
  })

  it('plant nach stop() nichts mehr ein, auch wenn der Abruf gerade lief', async () => {
    vi.useFakeTimers()
    let release: (value: number) => void = () => {}
    const load = vi.fn(() => new Promise<number>((resolve) => (release = resolve)))
    const stop = startPolling(load)
    expect(load).toHaveBeenCalledTimes(1)
    stop()
    release(5)
    await vi.advanceTimersByTimeAsync(60_000)
    expect(load).toHaveBeenCalledTimes(1)
  })
})
