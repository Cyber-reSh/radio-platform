import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import OpenInvitations from '../src/components/OpenInvitations.vue'
import SettingsView from '../src/views/SettingsView.vue'
import TeamTab from '../src/views/station/TeamTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import type { OpenInvitation, StationDetail } from '../src/types'

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail
const open: OpenInvitation = { id: 'i1', email: 'neu@example.org', role: 'station_team', role_label: 'Sender-Team', invited_by: 'Mia', created_at: '2026-12-20T10:00:00+01:00', expires_at: '2026-12-27T10:00:00+01:00', expired: false }
const expired: OpenInvitation = { ...open, id: 'i2', email: 'alt@example.org', role_label: 'Werbekunde', invited_by: null, expires_at: '2026-12-01T10:00:00+01:00', expired: true }

type Call = { method: string; url: string }
function respond(routes: Record<string, () => { status?: number; body?: unknown }>): Call[] {
  const calls: Call[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url })
    const { status = 200, body = {} } = routes[`${method} ${url}`]?.() ?? {}
    return new Response(status === 204 ? null : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  }))
  return calls
}

// Issue 197: Wer einlädt, sieht offene Einladungen und kann sie erneut schicken oder zurückziehen.
describe('Offene Einladungen', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('zeigt Adresse, Rolle und Frist; abgelaufene sind als solche erkennbar', async () => {
    respond({ 'GET /api/invitations?station=visador': () => ({ body: { invitations: [open, expired] } }) })
    const wrapper = mount(OpenInvitations, { props: { station: 'visador' } })
    await flushPromises()
    // Die Uhrzeit folgt der Zeitzone des Browsers, der Test vergleicht deshalb nur den Tag.
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('neu@example.org')
    expect(rows[0]!.text()).toContain('Sender-Team')
    expect(rows[0]!.text()).toContain('gilt bis 27.12.2026')
    expect(rows[1]!.text()).toContain('abgelaufen am 01.12.2026')
    expect(rows[1]!.find('.rp-status--warn').exists()).toBe(true)
  })

  it('bleibt unsichtbar, solange keine Einladung offen ist', async () => {
    respond({ 'GET /api/invitations?station=visador': () => ({ body: { invitations: [] } }) })
    const wrapper = mount(OpenInvitations, { props: { station: 'visador' } })
    await flushPromises()
    expect(wrapper.text()).toBe('')
  })

  it('schickt erneut und zeigt die Meldung mit dem Hinweis auf den Spam-Ordner', async () => {
    const calls = respond({
      'GET /api/invitations?station=visador': () => ({ body: { invitations: [open] } }),
      'POST /api/invitations/i1/resend': () => ({ status: 201, body: { message: 'Wir haben neu@example.org eine Einladung geschickt. Sie gilt 168 Stunden.' } }),
    })
    const wrapper = mount(OpenInvitations, { props: { station: 'visador' } })
    await flushPromises()
    await wrapper.get('button[title="Einladung an neu@example.org erneut schicken"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="status"]').text()).toMatch(/neu@example\.org eine Einladung geschickt.*Spam- oder Werbeordner/)
    expect(calls.map((c) => c.method)).toEqual(['GET', 'POST', 'GET'])
  })

  it('zieht erst nach der Rückfrage zurück und nennt den Grund, wenn es nicht klappt', async () => {
    let gone = false
    const calls = respond({
      'GET /api/invitations': () => ({ body: { invitations: gone ? [] : [open] } }),
      'DELETE /api/invitations/i1': () => (gone ? { status: 404, body: { error: { code: 'not_found', message: 'Diese Einladung ist nicht mehr offen.' } } } : { status: 204 }),
    })
    const wrapper = mount(OpenInvitations)
    await flushPromises()
    const button = wrapper.get('button[title="Einladung an neu@example.org zurückziehen"]')
    await button.trigger('click')
    expect(confirmState.request?.lines[0]).toContain('Der Link aus der Mail an neu@example.org gilt danach nicht mehr')
    answerConfirm(false)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'DELETE')).toHaveLength(0)

    await button.trigger('click')
    gone = true
    answerConfirm(true)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Diese Einladung ist nicht mehr offen.')
    expect(wrapper.find('table').exists()).toBe(false)
  })

  it('steht im Team eines Senders und bei den Betreibern und lädt nach einer neuen Einladung neu', async () => {
    let invitations: OpenInvitation[] = []
    const calls = respond({
      'GET /api/stations/visador/members': () => ({ body: { members: [] } }),
      'GET /api/invitations?station=visador': () => ({ body: { invitations } }),
      'GET /api/invitations': () => ({ body: { invitations: [{ ...open, role_label: 'Betrieb' }] } }),
      'GET /api/settings': () => ({ body: { settings: [] } }),
      'POST /api/invitations': () => ({ status: 201, body: { message: 'Wir haben neu@example.org eine Einladung geschickt.' } }),
    })
    const team = mount(TeamTab, { props: { station, manage: true } })
    await flushPromises()
    expect(team.text()).not.toContain('Offene Einladungen')
    invitations = [open]
    await team.get('#invite-email').setValue('neu@example.org')
    await team.get('form').trigger('submit')
    await flushPromises()
    expect(team.text()).toContain('Offene Einladungen')
    expect(calls.filter((c) => c.url === '/api/invitations?station=visador')).toHaveLength(2)

    const settings = mount(SettingsView, { global: { stubs: { RouterLink: true } } })
    await flushPromises()
    expect(settings.text()).toContain('Offene Einladungen')
    expect(settings.text()).toContain('Betrieb')
  })
})
