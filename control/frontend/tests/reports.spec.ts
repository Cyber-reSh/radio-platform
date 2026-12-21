import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import ReportDocument from '../src/components/ReportDocument.vue'
import SharedReportView from '../src/views/SharedReportView.vue'
import { isAdvertiserOnly, session } from '../src/session'
import { periodLabel, type MediaReportData } from '../src/lib/reports'

enableAutoUnmount(afterEach)

function report(current: boolean): MediaReportData {
  return {
    station: { name: 'Visador Radio', slug: 'visador' }, period: '2026-11', period_label: 'November 2026', version: 2,
    version_created_at: '10.12.2026', current, brand: { color: '#d61f7a', text: '#ffffff', logo: false },
    figures: [{ key: 'sessions', label: 'Sitzungen', value: '1.234', previous_month: '+4,0 %', previous_year: null, definition: 'Gezählte Sitzungen ab 60 Sekunden.' }],
    sections: [{ key: 'region', title: 'Regionen', definition: 'Nach der Adresse des Hörers.', columns: ['Regionen', 'Anteil'], rows: [['Hamburg, DE', '62,1 %']], chart: '<svg xmlns="http://www.w3.org/2000/svg" role="img"><title>Regionen</title></svg>' }],
    rules: [{ label: 'Mindestdauer einer Sitzung', value: '60 Sekunden' }], definition: 'Gezählt werden Sitzungen ab 60 Sekunden.',
    attribution: 'IP Geolocation by DB-IP', pdf_url: '/api/x.pdf', logo_url: null, expires_at: '2026-12-31T12:00:00+01:00',
  }
}

describe('Mediadaten', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('nennt Definition und Vergleich jeder Kennzahl', () => {
    const wrapper = mount(ReportDocument, { props: { report: report(true) } })
    expect(wrapper.text()).toContain('Gezählte Sitzungen ab 60 Sekunden.')
    expect(wrapper.text()).toContain('Vormonat +4,0 %')
    expect(wrapper.find('[data-testid="report-superseded"]').exists()).toBe(false)
    expect(wrapper.find('.rp-report__chart svg title').text()).toBe('Regionen')
  })

  it('weist auf eine neuere Fassung hin', () => {
    const wrapper = mount(ReportDocument, { props: { report: report(false) } })
    expect(wrapper.find('[data-testid="report-superseded"]').text()).toContain('Für diesen Monat gibt es eine neuere Fassung.')
  })

  it('zeigt beim abgelaufenen Link den Grund vom Server', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ error: { code: 'not_found', message: 'Diese Freigabe ist abgelaufen. Frag beim Sender nach einem neuen Link.' } }), { status: 404, headers: { 'Content-Type': 'application/json' } })))
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/shared', component: SharedReportView }] })
    await router.push(`/shared#${'a'.repeat(64)}`)
    const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router] } })
    await flushPromises()
    expect(wrapper.text()).toContain('Diese Freigabe ist abgelaufen. Frag beim Sender nach einem neuen Link.')
    expect(wrapper.find('[data-testid="report"]').exists()).toBe(false)
  })

  it('zeigt die freigegebenen Mediadaten ohne Anmeldung', async () => {
    const fetch = vi.fn(async () => new Response(JSON.stringify(report(true)), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    vi.stubGlobal('fetch', fetch)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/shared', component: SharedReportView }] })
    await router.push(`/shared#${'b'.repeat(64)}`)
    const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router] } })
    await flushPromises()
    // Das Token steht im Fragment und geht als Kopfzeile an die API, nie im Pfad (#71).
    const [url, init] = fetch.mock.calls[0] as unknown as [string, RequestInit]
    expect(url).toBe('/api/shared')
    expect((init.headers as Record<string, string>)['X-Link-Token']).toBe('b'.repeat(64))
    expect(wrapper.find('[data-testid="report"]').text()).toContain('Visador Radio')
    expect(wrapper.find('[data-testid="shared-pdf"]').exists()).toBe(true)
    expect(wrapper.html()).not.toContain('b'.repeat(64))
  })

  it('leitet Links mit Token im Pfad auf die Form mit Fragment um (#71)', async () => {
    const { routes } = await import('../src/router')
    const router = createRouter({ history: createMemoryHistory(), routes })
    const token = 'c'.repeat(64)
    for (const [old, path] of [[`/shared/${token}`, '/shared'], [`/invite/${token}`, '/invite'], [`/password/reset/${token}`, '/password/reset']] as const) {
      const target = router.resolve(old)
      const record = target.matched[target.matched.length - 1]!
      const redirect = typeof record.redirect === 'function' ? record.redirect(target, target) : record.redirect
      expect(redirect).toEqual({ path, hash: `#${token}` })
    }
    const { linkToken } = await import('../src/lib/linkToken')
    expect(linkToken({ hash: `#${token}` })).toBe(token)
    expect(linkToken({ hash: '#kurz' })).toBeNull()
    expect(linkToken({ hash: '' })).toBeNull()
  })

  it('erkennt Konten, die nur Werbekunde sind', () => {
    session.user = { id: '1', name: 'w', email: 'w@example.org', is_operator: false, memberships: [{ station: 'visador', station_name: 'Visador', role: 'advertiser' }] }
    expect(isAdvertiserOnly()).toBe(true)
    session.user.memberships.push({ station: 'luebeck', station_name: 'Lübeck', role: 'station_team' })
    expect(isAdvertiserOnly()).toBe(false)
    session.user = null
    expect(periodLabel('2026-03')).toBe('März 2026')
  })
})
