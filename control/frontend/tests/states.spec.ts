import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import LiveTab from '../src/views/station/LiveTab.vue'
import TeamTab from '../src/views/station/TeamTab.vue'
import AuditView from '../src/views/AuditView.vue'
import StationsView from '../src/views/StationsView.vue'
import { session } from '../src/session'
import type { Me, StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail
const operator = { id: '1', name: 'mia', email: 'mia@example.org', is_operator: true, memberships: [] } as unknown as Me
const teamMember = { id: '2', name: 'ole', email: 'ole@example.org', is_operator: false, memberships: [] } as unknown as Me

function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

/** Antwortet erst, wenn der Test `release()` ruft: So bleibt der Ladezustand sichtbar. */
function deferred(body: unknown) {
  let release: () => void = () => {}
  const gate = new Promise<void>((resolve) => (release = resolve))
  vi.stubGlobal('fetch', vi.fn(async () => {
    await gate
    return json(body)
  }))
  return { release }
}

afterEach(() => {
  vi.unstubAllGlobals()
  session.user = null
})

describe('Live-Daten', () => {
  const empty = { live: null, streams: [], refresh_seconds: 10, stale_after_seconds: 30 }

  it('zeigt beim Laden einen Hinweis und danach den Leerzustand', async () => {
    session.user = operator
    const { release } = deferred(empty)
    const wrapper = mount(LiveTab, { props: { station, manage: false } })
    await flushPromises()
    expect(wrapper.text()).toContain('Lade die Live-Daten …')
    release()
    await flushPromises()
    expect(wrapper.text()).not.toContain('Lade die Live-Daten')
    expect(wrapper.get('[data-testid="live-empty"]').text()).toContain('alle 10 Sekunden')
  })

  it('nennt dem Betreiber den Dienst und dem Sender-Team den Betreiber', async () => {
    session.user = operator
    vi.stubGlobal('fetch', vi.fn(async () => json(empty)))
    const forOperator = mount(LiveTab, { props: { station, manage: false } })
    await flushPromises()
    expect(forOperator.get('[data-testid="live-empty"]').text()).toContain('Prüfe den Dienst worker')
    forOperator.unmount()

    session.user = teamMember
    const forTeam = mount(LiveTab, { props: { station, manage: false } })
    await flushPromises()
    const text = forTeam.get('[data-testid="live-empty"]').text()
    expect(text).toContain('gib dem Betreiber Bescheid')
    expect(text).not.toMatch(/worker/i)
  })
})

describe('Team', () => {
  it('zeigt ein leeres Team mit dem nächsten Schritt', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => json({ members: [] })))
    const wrapper = mount(TeamTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="team-empty"]').text()).toContain('Lade unten die erste Person ein')
    expect(wrapper.find('table').exists()).toBe(false)
  })
})

describe('Senderliste', () => {
  it('sagt dem Sender-Team ohne Sender, wer es freischaltet', async () => {
    session.user = teamMember
    vi.stubGlobal('fetch', vi.fn(async () => json({ stations: [] })))
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: StationsView }, { path: '/stations/:slug', component: { template: '<p/>' } }] })
    const wrapper = mount(StationsView, { global: { plugins: [router] } })
    await flushPromises()
    expect(wrapper.text()).toContain('Dir ist noch kein Sender zugeordnet.')
    expect(wrapper.text()).not.toContain('Neuer Sender')
  })
})

describe('Protokoll', () => {
  it('räumt eine alte Fehlermeldung weg, sobald der Abruf wieder klappt (#11)', async () => {
    let fail = true
    vi.stubGlobal('fetch', vi.fn(async () => fail
      ? json({ error: { code: 'unavailable', message: 'Das Protokoll ist gerade nicht erreichbar. Lade die Seite gleich noch einmal.' } }, 503)
      : json({ events: [], has_more: false })))
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/audit', component: AuditView }] })
    await router.push('/audit')
    const wrapper = mount(AuditView, { global: { plugins: [router] } })
    await flushPromises()
    expect(wrapper.text()).toContain('Das Protokoll ist gerade nicht erreichbar.')

    fail = false
    await router.push('/audit?page=2')
    await flushPromises()
    expect(wrapper.text()).not.toContain('nicht erreichbar')
    expect(wrapper.text()).toContain('Auf dieser Seite stehen keine Einträge mehr.')
  })
})
