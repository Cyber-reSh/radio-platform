import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import EdgesView from '../src/views/EdgesView.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { deleteImpact, drainSentence, formatMbit, groupCounts, groupState, nodeState, nodeSummary, nodeUsage } from '../src/lib/edges'
import type { EdgeGroup, EdgeNode, EdgeOverview } from '../src/types'

enableAutoUnmount(afterEach)

const nord: EdgeGroup = {
  name: 'nord', capacity_tx_mbit: 900, capacity_rx_mbit: 400, scale_up_percent: 65, scale_down_percent: 25,
  min_active: 1, max_nodes: 6, min_spare: 1, max_spare: 2, server_type: 'cpx31', location: 'nbg1',
  status: { provisioning: 1, ready: 1, active: 2, draining: 1, usage_percent: 48, message: null },
}
const sued: EdgeGroup = { ...nord, name: 'sued', status: null }
const active: EdgeNode = {
  hostname: 'edge-nord-a1', group: 'nord', state: 'active', since: '2026-12-25T11:50:00+00:00', addresses: ['203.0.113.7', '2001:db8::7'],
  tx_bps: 450_000_000, rx_bps: 1_000_000, listeners: 3520, message: null, reported: true, credentials: 'valid',
}
const draining: EdgeNode = { ...active, hostname: 'edge-nord-b2', state: 'draining', listeners: 12, tx_bps: 4_200_000, message: 'Die Gruppe braucht weniger Server.' }
const pending: EdgeNode = { ...active, hostname: 'edge-nord-c3', state: 'provisioning', addresses: [], tx_bps: null, rx_bps: null, listeners: null, message: 'Hetzner legt keinen weiteren Server an (resource_limit_exceeded). Nächster Versuch in 60 s.' }
const lost: EdgeNode = { ...active, hostname: 'edge-nord-d4', reported: false }

function overview(change: Partial<EdgeOverview> = {}): EdgeOverview {
  return {
    groups: [nord, sued],
    nodes: [active, draining, pending],
    problems: [],
    eas: { state: 'ok', last_report_at: '2026-12-25T12:00:00+00:00', message: null },
    sync: { state: 'ok', message: null, written_at: '2026-12-25T11:59:00+00:00' },
    certificate: { state: 'ok', not_after: '2027-03-01T00:00:00+00:00', message: null },
    settings: { drain_listener_threshold: 3, drain_max_duration_minutes: 360, dns_redirect_duration_hours: 24 },
    refresh_seconds: 10,
    ...change,
  }
}

type Call = { method: string; url: string; body: Record<string, unknown> | null }
type Routes = Record<string, () => { status?: number; body?: unknown }>
function respond(routes: Routes): Call[] {
  const calls: Call[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: typeof init?.body === 'string' ? JSON.parse(init.body) : null })
    const { status = 200, body = {} } = routes[`${method} ${url}`]?.() ?? {}
    return new Response(status === 204 ? null : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  }))
  return calls
}

async function open(data: EdgeOverview = overview(), routes: Routes = {}) {
  const calls = respond({ 'GET /api/edges': () => ({ body: data }), ...routes })
  const wrapper = mount(EdgesView)
  await flushPromises()
  return { wrapper, calls }
}

describe('Edge-Server', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  it('zeigt je Gruppe Server, Auslastung und Grenzen', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('[data-testid="edge-groups"] tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('nord')
    expect(rows[0]!.text()).toContain('cpx31 · nbg1')
    expect(rows[0]!.text()).toContain('2 aktiv · 1 Reserve · 1 unterwegs · 1 läuft aus')
    expect(rows[0]!.text()).toContain('48 %')
    expect(rows[0]!.text()).toContain('Ausbau ab 65 %, Abbau unter 25 %')
    expect(rows[0]!.text()).toContain('1 bis 6 Server')
    expect(rows[0]!.find('.rp-status--ok').exists()).toBe(true)
    expect(rows[1]!.find('.rp-status--off').attributes('title')).toContain('noch kein Stand von eas')
    expect(wrapper.text()).toContain('bis weniger als 3 Hörer verbunden sind, längstens 6 Stunden')
  })

  it('zeigt jeden Server mit Zustand als Icon, Last und der Meldung von eas', async () => {
    const { wrapper } = await open(overview({ nodes: [active, draining, pending, lost] }))
    const rows = wrapper.findAll('[data-testid="edge-nodes"] tbody tr')
    expect(rows).toHaveLength(4)
    expect(rows[0]!.text()).toContain('edge-nord-a1')
    expect(rows[0]!.find('.rp-status--ok').text()).toContain('aktiv')
    expect(rows[0]!.text()).toContain('3.520')
    expect(rows[0]!.text()).toContain('450 Mbit/s')
    expect(rows[0]!.text()).toContain('50 %')
    expect(rows[1]!.find('.rp-status--warn').text()).toContain('läuft aus')
    expect(rows[1]!.text()).toContain('4,2 Mbit/s')
    expect(rows[1]!.text()).toContain('Die Gruppe braucht weniger Server.')
    expect(rows[2]!.find('.rp-status--warn').text()).toContain('wird eingerichtet')
    expect(rows[2]!.text()).toContain('resource_limit_exceeded')
    expect(rows[3]!.find('.rp-status--error').text()).toContain('von eas nicht mehr gemeldet')
  })

  it('sagt, wenn noch keine Gruppe und kein Server da ist', async () => {
    const { wrapper } = await open(overview({ groups: [], nodes: [] }))
    expect(wrapper.get('[data-testid="edge-groups"]').text()).toContain('Noch keine Gruppe')
    expect(wrapper.get('[data-testid="edge-nodes"]').text()).toContain('Es läuft kein Edge-Server')
  })

  it('meldet Störungen von eas, einen stillen eas und ein Consul, das nicht antwortet', async () => {
    const down = 'Consul antwortet nicht. Die Gruppen gelten weiter mit dem letzten Stand; prüfe den Dienst consul auf dem Origin.'
    const { wrapper, calls } = await open(
      overview({
        problems: ['Cloudflare antwortet nicht.', 'Knotengruppe „west“: max_nodes fehlt.'],
        eas: { state: 'stale', last_report_at: '2026-12-25T11:00:00+00:00', message: 'eas meldet sich nicht mehr. Prüfe den Dienst mit „docker compose logs eas“.' },
        sync: { state: 'failed', message: down, written_at: '2026-12-25T10:00:00+00:00' },
      }),
      { 'POST /api/edges/sync': () => ({ body: { sync: { state: 'ok', message: null, written_at: '2026-12-25T12:01:00+00:00' } } }) },
    )
    const alerts = wrapper.findAll('[role="alert"]').map((a) => a.text())
    expect(alerts.some((t) => t.includes('eas meldet sich nicht mehr') && t.includes('25.12.2026'))).toBe(true)
    expect(alerts.some((t) => t.includes(down))).toBe(true)
    expect(alerts.some((t) => t.includes('Cloudflare antwortet nicht.') && t.includes('Knotengruppe „west“'))).toBe(true)

    await wrapper.get('[data-testid="edge-sync"]').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url === '/api/edges/sync')).toBe(true)
    expect(wrapper.text()).not.toContain(down)
    expect(wrapper.get('[role="status"]').text()).toContain('stehen wieder in Consul')
  })

  it('meldet ein fehlendes oder bald ablaufendes Zertifikat', async () => {
    const missing = 'Das Zertifikat der Edge-Server liegt noch nicht unter /edge-cert/edge.pem. Prüfe EDGE_DOMAIN in der .env des Origin.'
    let page = await open(overview({ certificate: { state: 'missing', not_after: null, message: missing } }))
    let alert = page.wrapper.get('[data-testid="edge-certificate"]')
    expect(alert.text()).toContain('Das Zertifikat der Edge-Server fehlt')
    expect(alert.text()).toContain(missing)
    expect(alert.classes()).toContain('bc-alert--bad')

    page = await open(overview({ certificate: { state: 'expiring', not_after: '2027-01-02T10:00:00+00:00', message: 'Das Zertifikat der Edge-Server läuft in 8 Tagen ab.' } }))
    alert = page.wrapper.get('[data-testid="edge-certificate"]')
    expect(alert.text()).toContain('läuft bald ab')
    expect(alert.text()).toContain('02.01.2027')
    expect(alert.classes()).toContain('bc-alert--warn')

    page = await open(overview())
    expect(page.wrapper.find('[data-testid="edge-certificate"]').exists()).toBe(false)
    // Ohne eingerichtete Edge-Server braucht niemand das Zertifikat.
    page = await open(overview({ sync: { state: 'off', message: 'Edge-Server sind nicht eingerichtet.', written_at: null }, certificate: { state: 'missing', not_after: null, message: missing } }))
    expect(page.wrapper.find('[data-testid="edge-certificate"]').exists()).toBe(false)
  })

  it('erklärt, wenn Edge-Server nicht eingerichtet sind', async () => {
    const message = 'Edge-Server sind auf dieser Plattform nicht eingerichtet: CONSUL_HTTP_ADDR ist leer.'
    const { wrapper } = await open(overview({ eas: { state: 'off', last_report_at: null, message: null }, sync: { state: 'off', message, written_at: null } }))
    expect(wrapper.text()).toContain(message)
    expect(wrapper.find('[data-testid="edge-sync"]').exists()).toBe(false)
  })

  it('legt eine Gruppe mit Zahlen an und zeigt den Fehler am Feld', async () => {
    let attempt = 0
    const { wrapper, calls } = await open(overview({ groups: [] }), {
      'POST /api/edges/groups': () => (++attempt === 1
        ? { status: 422, body: { error: { code: 'invalid_input', message: 'Der Abbau (70 %) muss unter dem Ausbau (70 %) liegen.', fields: { scale_down_percent: 'Wähle für den Abbau einen kleineren Wert.' } } } }
        : { status: 201, body: { group: { ...nord, status: undefined }, sync: { state: 'ok', message: null, written_at: null } } }),
    })
    await wrapper.get('[data-testid="edge-group-new"]').trigger('click')
    await wrapper.get('#edge-name').setValue('nord')
    await wrapper.get('#edge-server-type').setValue('cpx31')
    await wrapper.get('#edge-location').setValue('nbg1')
    await wrapper.get('#edge-capacity-tx').setValue('900')
    await wrapper.get('#edge-scale-down').setValue('70')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('#edge-scale-down-error').text()).toContain('kleineren Wert')
    expect(wrapper.get('[role="alert"]').text()).toContain('Der Abbau (70 %)')

    await wrapper.get('#edge-scale-down').setValue('25')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const posts = calls.filter((c) => c.method === 'POST')
    expect(posts).toHaveLength(2)
    expect(posts[1]!.body).toEqual({
      name: 'nord', capacity_tx_mbit: 900, capacity_rx_mbit: 1000, scale_up_percent: 70, scale_down_percent: 25,
      min_active: 1, max_nodes: 3, min_spare: 0, max_spare: 1, server_type: 'cpx31', location: 'nbg1',
    })
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.get('[role="status"]').text()).toContain('„nord“ ist angelegt')
  })

  it('warnt, wenn die Gruppe gespeichert ist, Consul sie aber nicht bekommen hat', async () => {
    const down = 'Consul antwortet nicht. Die Gruppen gelten weiter mit dem letzten Stand; prüfe den Dienst consul auf dem Origin.'
    const failed = { state: 'failed' as const, message: down, written_at: null }
    let current = overview()
    const { wrapper } = await open(current, {
      'GET /api/edges': () => ({ body: current }),
      'PATCH /api/edges/groups/nord': () => {
        current = overview({ sync: failed })
        return { body: { group: nord, sync: failed } }
      },
    })
    await wrapper.get('[data-testid="edge-group-edit-nord"]').trigger('click')
    expect((wrapper.get('#edge-name').element as HTMLInputElement).disabled).toBe(true)
    await wrapper.get('#edge-max-nodes').setValue('9')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.findAll('[role="alert"]').some((a) => a.text().includes(down))).toBe(true)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })

  it('ändert eine Gruppe ohne den Namen mitzuschicken', async () => {
    const { wrapper, calls } = await open(overview(), {
      'PATCH /api/edges/groups/nord': () => ({ body: { group: { ...nord, max_nodes: 9 }, sync: { state: 'ok', message: null, written_at: null } } }),
    })
    await wrapper.get('[data-testid="edge-group-edit-nord"]').trigger('click')
    await wrapper.get('#edge-max-nodes').setValue('9')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH')!
    expect(patch.body).toEqual({
      capacity_tx_mbit: 900, capacity_rx_mbit: 400, scale_up_percent: 65, scale_down_percent: 25,
      min_active: 1, max_nodes: 9, min_spare: 1, max_spare: 2, server_type: 'cpx31', location: 'nbg1',
    })
    expect(wrapper.get('[role="status"]').text()).toContain('„nord“ ist geändert')
  })

  it('fragt vor dem Löschen mit Servern und Hörern nach', async () => {
    const { wrapper, calls } = await open(overview(), {
      'DELETE /api/edges/groups/nord': () => ({ body: { message: 'Die Gruppe „nord“ ist gelöscht. Ihre Server nehmen keine neuen Hörer mehr an.', sync: { state: 'ok', message: null, written_at: null } } }),
    })
    await wrapper.get('[data-testid="edge-group-delete-nord"]').trigger('click')
    await flushPromises()
    expect(confirmState.request?.title).toBe('Gruppe „nord“ löschen?')
    expect(confirmState.request?.lines.join(' ')).toContain('3 Server')
    expect(confirmState.request?.lines.join(' ')).toContain('3.532 Hörer')
    expect(confirmState.request?.items).toEqual(['edge-nord-a1 (3.520 Hörer)', 'edge-nord-b2 (12 Hörer)', 'edge-nord-c3 (Hörer unbekannt)'])
    expect(confirmState.request?.tone).toBe('danger')
    answerConfirm(false)
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false)

    await wrapper.get('[data-testid="edge-group-delete-nord"]').trigger('click')
    await flushPromises()
    answerConfirm(true)
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE' && c.url === '/api/edges/groups/nord')).toBe(true)
    expect(wrapper.get('[role="status"]').text()).toContain('„nord“ ist gelöscht')
  })

  it('holt den Stand im eingestellten Abstand neu', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const { calls } = await open(overview({ refresh_seconds: 45 }))
    expect(calls.filter((c) => c.method === 'GET')).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(44_000)
    expect(calls.filter((c) => c.method === 'GET')).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(1_000)
    expect(calls.filter((c) => c.method === 'GET')).toHaveLength(2)
  })

  it('zeigt die Meldung der Plattform, wenn der Stand nicht lädt', async () => {
    respond({ 'GET /api/edges': () => ({ status: 503, body: { error: { code: 'unavailable', message: 'Die Datenbank antwortet gerade nicht. Lade die Seite gleich noch einmal.' } } }) })
    const wrapper = mount(EdgesView)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Die Datenbank antwortet gerade nicht.')
  })
})

describe('Rechnen für die Edge-Seite', () => {
  it('nennt Bandbreite in Mbit/s', () => {
    expect(formatMbit(null)).toBe('–')
    expect(formatMbit(0)).toBe('0 Mbit/s')
    expect(formatMbit(4_250_000)).toBe('4,3 Mbit/s')
    expect(formatMbit(1_234_000_000)).toBe('1.234 Mbit/s')
  })

  it('rechnet die Auslastung eines Servers gegen die Bandbreite seiner Gruppe', () => {
    expect(nodeUsage(active, [nord])).toBe(50)
    expect(nodeUsage(pending, [nord])).toBeNull()
    expect(nodeUsage({ ...active, group: 'west' }, [nord])).toBeNull()
  })

  it('ordnet jedem Zustand ein Icon und ein Wort zu', () => {
    expect(nodeState({ ...active, state: 'ready' })).toEqual({ state: 'off', label: 'bereit als Reserve' })
    expect(nodeState({ ...active, state: 'deprovisioning' })).toEqual({ state: 'warn', label: 'wird entfernt' })
    expect(nodeState({ ...active, state: 'deprovisioned' })).toEqual({ state: 'off', label: 'entfernt' })
    expect(nodeState({ ...active, state: 'neu' as EdgeNode['state'] })).toEqual({ state: 'warn', label: 'neu' })
    expect(nodeSummary(active)).toBe('aktiv · 3.520 Hörer · 450 Mbit/s')
    expect(nodeSummary(pending)).toBe('wird eingerichtet')
  })

  it('bewertet eine Gruppe nach Meldung, Schwelle und Mindestzahl', () => {
    expect(groupState(nord)).toEqual({ state: 'ok', label: 'im Rahmen' })
    expect(groupState({ ...nord, status: { ...nord.status!, usage_percent: 66 } })).toEqual({ state: 'warn', label: 'über der Schwelle von 65 %' })
    expect(groupState({ ...nord, status: { ...nord.status!, message: 'Die Höchstzahl von 6 Servern ist erreicht.' } }).label).toContain('Höchstzahl')
    expect(groupState({ ...nord, min_active: 3 })).toEqual({ state: 'warn', label: 'weniger als 3 aktiv' })
    expect(groupCounts({ ...nord, status: { ...nord.status!, ready: 0, provisioning: 0, draining: 2 } })).toBe('2 aktiv · 2 laufen aus')
    expect(groupCounts(sued)).toBe('–')
  })

  it('fasst die Fristen in einen Satz, auch mit anderen Werten', () => {
    expect(drainSentence({ drain_listener_threshold: 10, drain_max_duration_minutes: 30, dns_redirect_duration_hours: 2 }))
      .toBe('Ein auslaufender Server bleibt, bis weniger als 10 Hörer verbunden sind, längstens 30 Minuten. Sein Name zeigt danach 2 Stunden auf den Verteiler.')
    expect(drainSentence({ drain_listener_threshold: 1, drain_max_duration_minutes: 60, dns_redirect_duration_hours: 1 }))
      .toBe('Ein auslaufender Server bleibt, bis weniger als 1 Hörer verbunden ist, längstens 1 Stunde. Sein Name zeigt danach 1 Stunde auf den Verteiler.')
    expect(drainSentence({ drain_listener_threshold: 0, drain_max_duration_minutes: 90, dns_redirect_duration_hours: 0 }))
      .toBe('Ein auslaufender Server bleibt 90 Minuten und wird dann entfernt. Sein Name wird danach sofort gelöscht.')
  })

  it('zählt für das Löschen nur Server, die noch laufen', () => {
    const impact = deleteImpact(nord, [active, draining, { ...active, hostname: 'edge-nord-x', state: 'deprovisioned' }, { ...active, group: 'sued' }])
    expect(impact.servers.map((s) => s.hostname)).toEqual(['edge-nord-a1', 'edge-nord-b2'])
    expect(impact.listeners).toBe(3532)
  })
})
