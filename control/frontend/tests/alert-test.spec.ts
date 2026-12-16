import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import OverviewTab from '../src/views/station/OverviewTab.vue'
import { session } from '../src/session'
import type { StationDetail } from '../src/types'

const station = { slug: 'visador', name: 'Visador Radio', enabled: true, alert_emails: ['alarm@example.org'] } as unknown as StationDetail

describe('Testalarm', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('kündigt die Testmail mit Hinweis auf den Spam-Ordner an', async () => {
    session.meta = { spam_folder_notice: 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.', version: '1', platform_name: 'X', platform_host: 'h', ingest_host: 'i' }
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'Wir haben eine Testmail an alarm@example.org geschickt.' }), { status: 202, headers: { 'Content-Type': 'application/json' } })))
    const wrapper = mount(OverviewTab, { props: { station, manage: true } })
    await wrapper.get('[data-testid="alert-test"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Testalarm ist unterwegs')
    expect(wrapper.text()).toContain('Spam- oder Werbeordner')
  })

  it('zeigt den Knopf nur mit Verwaltungsrechten', () => {
    const wrapper = mount(OverviewTab, { props: { station, manage: false } })
    expect(wrapper.find('[data-testid="alert-test"]').exists()).toBe(false)
  })
})
