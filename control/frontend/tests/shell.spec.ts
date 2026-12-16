import { beforeEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import Shell from '../src/layout/Shell.vue'
import { session } from '../src/session'
import { THEME_STORAGE_KEY } from '../src/theme'

async function mountShell(isOperator: boolean) {
  session.loaded = true
  session.meta = { spam_folder_notice: 'Spam', version: '1.2.3', platform_name: 'Funkhaus Nord', platform_host: 'stream.example.org', ingest_host: 'ingest.example.org' }
  session.user = { id: '1', name: 'mia', email: 'mia@example.org', is_operator: isOperator, memberships: [] }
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
  beforeEach(() => {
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
