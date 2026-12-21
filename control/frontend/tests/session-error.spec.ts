import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import SessionUnavailable from '../src/components/SessionUnavailable.vue'
import { loadSession, session } from '../src/session'

enableAutoUnmount(afterEach)

function reset(): void {
  session.user = null
  session.meta = null
  session.loaded = false
  session.error = null
}

afterEach(() => {
  vi.unstubAllGlobals()
  reset()
})

describe('Sitzung bei ausgefallener Plattform', () => {
  it('meldet einen Serverfehler als verständliche Meldung statt zu werfen', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => (url === '/api/meta'
      ? new Response('{}', { status: 200, headers: { 'Content-Type': 'application/json' } })
      : new Response('<html>Bad Gateway</html>', { status: 502, headers: { 'Content-Type': 'text/html' } }))))
    await expect(loadSession()).resolves.toBeUndefined()
    expect(session.loaded).toBe(false)
    expect(session.error).toContain('nicht erreichbar')
    expect(session.error).toContain('noch einmal')
  })

  it('löscht die Meldung nach einem erfolgreichen Abruf und fragt erneut an', async () => {
    session.error = 'alt'
    vi.stubGlobal('fetch', vi.fn(async (url: string) => (url === '/api/me'
      ? new Response('{"error":{"code":"unauthorized","message":"Bitte anmelden."}}', { status: 401, headers: { 'Content-Type': 'application/json' } })
      : new Response('{"version":"1"}', { status: 200, headers: { 'Content-Type': 'application/json' } }))))
    await loadSession()
    expect(session.error).toBeNull()
    expect(session.loaded).toBe(true)
    expect(session.user).toBeNull()
  })

  it('zeigt die Meldung mit Knopf zum Neuladen', () => {
    session.error = 'Der Server ist gerade nicht erreichbar (Status 502). Versuch es in ein paar Minuten noch einmal.'
    const wrapper = mount(SessionUnavailable)
    expect(wrapper.text()).toContain('Die Plattform antwortet gerade nicht')
    expect(wrapper.text()).toContain('Status 502')
    expect(wrapper.find('button').text()).toBe('Seite neu laden')
  })
})
