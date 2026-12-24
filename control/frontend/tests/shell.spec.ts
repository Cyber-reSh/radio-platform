import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import Shell from '../src/layout/Shell.vue'
import { session } from '../src/session'
import { THEME_STORAGE_KEY } from '../src/theme'
import type { OverviewResponse } from '../src/types'

enableAutoUnmount(afterEach)

function respondOverview(disturbed: number): void {
  const body: OverviewResponse = { stations: [], totals: { stations: 2, enabled: 2, disturbed, listeners: 0 }, backup: null, ingest: null, refresh_seconds: 10, stale_after_seconds: 30 }
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })))
}

async function mountShell(isOperator: boolean) {
  session.loaded = true
  session.meta = { spam_folder_notice: 'Spam', version: '1.2.3', platform_name: 'Funkhaus Nord', platform_host: 'stream.example.org', ingest_host: 'ingest.example.org' }
  session.user = { id: '1', name: 'mia', email: 'mia@example.org', is_operator: isOperator, memberships: [], second_factor: { enabled: false, recovery_codes_left: 0, setup_required: false } }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: Shell, children: [{ path: '', component: { template: '<p>Inhalt</p>' }, meta: { title: 'Übersicht' } }, { path: 'settings', component: { template: '<p/>' } }] }],
  })
  await router.push('/')
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()
  return wrapper
}

describe('Shell', () => {
  afterEach(() => vi.unstubAllGlobals())

  beforeEach(() => {
    respondOverview(0)
    localStorage.clear()
    document.documentElement.setAttribute('data-theme', 'light')
    document.body.innerHTML = ''
  })

  it('zeigt den Produktnamen aus den Einstellungen in der Wortmarke und das Band', async () => {
    const wrapper = await mountShell(false)
    const wordmark = wrapper.get('[data-testid="wordmark"]')
    expect(wordmark.text()).toBe('Funkhaus Nord')
    expect(wordmark.classes()).toContain('rp-wordmark')
    expect(wrapper.find('[data-testid="brandbar"]').classes()).toContain('bc-brandbar')
  })

  it('markiert die aktuelle Seite in der Leiste', async () => {
    const wrapper = await mountShell(false)
    const current = wrapper.get('.bc-rail__item[aria-current="page"]')
    expect(current.text()).toContain('Übersicht')
  })

  it('zeigt Betriebsseiten nur Betreibern', async () => {
    expect((await mountShell(false)).text()).not.toContain('Einstellungen')
    expect((await mountShell(true)).text()).toContain('Einstellungen')
  })

  it('Umschalter setzt data-theme und merkt ihn sich', async () => {
    const wrapper = await mountShell(false)
    await wrapper.get('[data-mode="dark"]').trigger('click')
    expect(document.documentElement.getAttribute('data-theme')).toBe('dark')
    expect(localStorage.getItem(THEME_STORAGE_KEY)).toBe('dark')
    expect(wrapper.get('[data-mode="dark"]').attributes('aria-pressed')).toBe('true')
    await wrapper.get('[data-mode="light"]').trigger('click')
    expect(localStorage.getItem(THEME_STORAGE_KEY)).toBe('light')
  })

  it('zählt Sender mit Störung an der Glocke und sagt es dem Screenreader', async () => {
    respondOverview(2)
    const wrapper = await mountShell(false)
    const bell = wrapper.get('[data-testid="bell"]')
    expect(bell.get('[data-testid="bell-count"]').text()).toBe('2')
    expect(bell.get('.bc-sr').text()).toBe('Leitstand: 2 Sender mit Störung')
    expect(bell.attributes('href')).toBe('/')
  })

  it('zeigt ohne Störung keinen Zähler an der Glocke', async () => {
    const wrapper = await mountShell(false)
    const bell = wrapper.get('[data-testid="bell"]')
    expect(bell.find('[data-testid="bell-count"]').exists()).toBe(false)
    expect(bell.get('.bc-sr').text()).toBe('Leitstand: keine Störung')
  })

  it('schließt die Leiste mit Escape und gibt den Fokus an den Menüknopf', async () => {
    const wrapper = await mountShell(false)
    await wrapper.get('.bc-burger').trigger('click')
    expect(wrapper.get('.bc-app').attributes('data-rail')).toBe('open')
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.get('.bc-app').attributes('data-rail')).toBe('closed')
    expect(document.activeElement).toBe(wrapper.get('.bc-burger').element)
  })
})
