import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import UsageReportTab from '../src/views/station/UsageReportTab.vue'
import { detailsBody, gapSpan, usageRange, type UsageSummary, type UsageTitle } from '../src/lib/usageReport'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const empty = { artist: '', title: '', album: '', label: '', label_code: '', isrc: '', catalogue_number: '' }

function title(overrides: Partial<UsageTitle> = {}): UsageTitle {
  return {
    raw_title: 'Nordwind - Deichgraf', artist: 'Nordwind', title: 'Deichgraf', album: null, label: null, label_code: null, isrc: null, catalogue_number: null,
    added: {}, is_music: true, missing: ['label', 'label_code', 'recording_id'], broadcasts: 3, played_seconds: 630, ...overrides,
  }
}

const summary: UsageSummary = {
  from: '2026-12-01', to: '2026-12-10', broadcasts: 1234, titles: 210, open_titles: 12, spoken: 3, music_seconds: 5400, airtime_seconds: 7200,
  airtime_complete: true, music_percent: 75, home_country: 'DE', average_home_listeners: 4.25, foreign_percent: 1.8, listeners_per_day: 60,
  gaps: { total: 2, rows: [
    { from: '2026-12-09T10:00:00+01:00', to: '2026-12-09T10:30:00+01:00', seconds: 1800, reasons: ['no_source', 'no_title'], title: null },
    { from: '2026-12-09T12:00:00+01:00', to: '2026-12-09T12:40:00+01:00', seconds: 2400, reasons: ['long_title'], title: 'Nordwind - Ebbe' },
  ] },
}

type Call = { method: string; url: URL; body: unknown }
let calls: Call[]
let rows: UsageTitle[]
let answer: (call: Call) => { status: number; body: unknown } | null

function respond(): void {
  vi.stubGlobal('fetch', vi.fn(async (address: string, init?: RequestInit) => {
    const call = { method: init?.method ?? 'GET', url: new URL(address, 'https://example.org'), body: init?.body ? JSON.parse(String(init.body)) : null }
    calls.push(call)
    const own = answer(call)
    const body = own?.body ?? (call.url.pathname.endsWith('/titles') ? { show: call.url.searchParams.get('show'), total: rows.length, rows } : summary)

    return new Response(JSON.stringify(body), { status: own?.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

async function open(manage = true, path = '/stations/visador/usage-report?from=2026-12-01&to=2026-12-10') {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:all(.*)*', component: { template: '<i />' } }] })
  await router.push(path)
  const wrapper = mount(UsageReportTab, { props: { station: { slug: 'visador', name: 'Visador Radio' } as StationDetail, manage }, global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()

  return { wrapper, router }
}

describe('Zeitraum der Sendemeldung (#177)', () => {
  it('kennt laufende und abgeschlossene Monate und Quartale, auch über den Jahreswechsel', () => {
    const day = new Date(2027, 1, 10)
    expect(usageRange('this_month', day)).toEqual({ from: '2027-02-01', to: '2027-02-10' })
    expect(usageRange('last_month', day)).toEqual({ from: '2027-01-01', to: '2027-01-31' })
    expect(usageRange('this_quarter', day)).toEqual({ from: '2027-01-01', to: '2027-02-10' })
    expect(usageRange('last_quarter', day)).toEqual({ from: '2026-10-01', to: '2026-12-31' })
  })

  it('nennt das Datum einer Lücke nur einmal, wenn sie am selben Tag endet', () => {
    expect(gapSpan('2026-12-09T10:00:00', '2026-12-09T10:30:00')).toBe('09.12.2026, 10:00 bis 10:30')
    expect(gapSpan('2026-12-09T23:50:00', '2026-12-10T00:20:00')).toBe('09.12.2026, 23:50 bis 10.12.2026, 00:20')
  })

  it('schickt nur ausgefüllte Angaben, damit leere Felder die der Quelle behalten', () => {
    expect(detailsBody('A - B', { ...empty, label: ' Kutter ', isrc: '  ' }, true)).toEqual({ raw_title: 'A - B', is_music: true, label: 'Kutter' })
  })
})

describe('Sendemeldung (#177)', () => {
  beforeEach(() => {
    calls = []
    rows = [title()]
    answer = () => null
    respond()
  })
  afterEach(() => vi.unstubAllGlobals())

  it('zeigt Kennzahlen und Lücken und verlinkt die drei Dateien mit dem Zeitraum', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('[data-testid="usage-broadcasts-figure"]').text()).toContain('1.234')
    expect(wrapper.get('[data-testid="usage-airtime-figure"]').text()).toContain('2,0')
    expect(wrapper.get('[data-testid="usage-music-figure"]').text()).toContain('75,0 %')
    expect(wrapper.get('[data-testid="usage-home-figure"]').text()).toContain('Hörer in Deutschland')
    const gaps = wrapper.findAll('[data-testid="usage-gap"]').map((gap) => gap.text())
    expect(gaps[0]).toContain('Keine Zuspielung oder nur Stille, Auf Sendung ohne Titelangabe')
    expect(gaps[1]).toContain('Nordwind - Ebbe')
    for (const file of ['broadcasts', 'titles', 'gaps']) {
      expect(wrapper.get(`[data-testid="usage-${file}"]`).attributes('href')).toBe(`/api/stations/visador/usage-report/${file}.csv?from=2026-12-01&to=2026-12-10`)
    }
  })

  it('sagt es, wenn für einen Teil der Zeit die Verbindungsdaten fehlen', async () => {
    answer = (call) => call.url.pathname.endsWith('/usage-report') ? { status: 200, body: { ...summary, airtime_complete: false } } : null
    const { wrapper } = await open()
    expect(wrapper.get('[data-testid="usage-airtime-figure"]').text()).toContain('unvollständig')
  })

  it('lädt bei einem neuen Zeitraum alles neu und schreibt ihn in die Adresse', async () => {
    const { wrapper, router } = await open()
    calls.length = 0
    await wrapper.findAll('[aria-label="Schnellauswahl Zeitraum"] button').find((b) => b.text() === 'Letztes Quartal')!.trigger('click')
    await flushPromises()
    const range = usageRange('last_quarter')
    expect(router.currentRoute.value.query).toMatchObject(range)
    expect(calls.map((call) => call.url.pathname)).toEqual(['/api/stations/visador/usage-report', '/api/stations/visador/usage-report/titles'])
    expect(calls.every((call) => call.url.searchParams.get('from') === range.from && call.url.searchParams.get('to') === range.to)).toBe(true)
  })

  it('nennt fehlende Angaben, speichert Nachgetragenes und lädt danach neu', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('[data-testid="usage-title"]').text()).toContain('Label, Labelcode, ISRC oder Katalognummer')
    await wrapper.get('[data-testid="usage-title"] button').trigger('click')
    await flushPromises()
    expect(document.activeElement?.id).toBe('usage-artist')
    expect(wrapper.get('#usage-artist').attributes('placeholder')).toBe('Nordwind')

    await wrapper.get('#usage-label').setValue('Kutter Records')
    await wrapper.get('#usage-isrc').setValue('DE-A12-26-00001')
    calls.length = 0
    rows = []
    await wrapper.get('.rp-usage__form').trigger('submit')
    await flushPromises()
    expect(calls[0]).toMatchObject({ method: 'PUT', body: { raw_title: 'Nordwind - Deichgraf', is_music: true, label: 'Kutter Records', isrc: 'DE-A12-26-00001' } })
    expect(calls.map((call) => call.method)).toEqual(['PUT', 'GET', 'GET'])
    expect(wrapper.find('.rp-usage__form').exists()).toBe(false)
    expect(wrapper.get('[data-testid="usage-titles-empty"]').text()).toContain('alle Pflichtangaben')
  })

  it('zeigt eine abgelehnte Angabe am Feld und behält die Eingaben', async () => {
    const { wrapper } = await open()
    await wrapper.get('[data-testid="usage-title"] button').trigger('click')
    await wrapper.get('#usage-isrc').setValue('falsch')
    answer = (call) => call.method === 'PUT' ? { status: 422, body: { error: { code: 'validation_failed', message: 'Bitte prüfe die Eingaben.', fields: { isrc: 'Ein ISRC hat zwölf Zeichen.' } } } } : null
    await wrapper.get('.rp-usage__form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('#usage-isrc-error').text()).toBe('Ein ISRC hat zwölf Zeichen.')
    expect((wrapper.get('#usage-isrc').element as HTMLInputElement).value).toBe('falsch')
  })

  it('füllt das Formular mit dem Nachgetragenen und markiert Wortbeiträge', async () => {
    rows = [title({ raw_title: 'Nachrichten', is_music: false, added: { label: 'Eigenproduktion' }, label: 'Eigenproduktion' })]
    const { wrapper } = await open()
    await wrapper.get('[data-testid="usage-title"] button').trigger('click')
    expect((wrapper.get('#usage-label').element as HTMLInputElement).value).toBe('Eigenproduktion')
    expect((wrapper.get('[data-testid="usage-no-music"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('zeigt die Antwort auf die jüngste Anfrage, auch wenn eine ältere später ankommt', async () => {
    const { wrapper } = await open()
    let release: () => void = () => undefined
    const late = new Promise<void>((resolve) => { release = resolve })
    vi.stubGlobal('fetch', vi.fn(async (address: string) => {
      const search = new URL(address, 'https://example.org').searchParams.get('search')
      if (search === 'alt') await late
      return new Response(JSON.stringify({ show: 'open', total: 1, rows: [title({ raw_title: String(search), artist: null, title: String(search) })] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }))
    await wrapper.get('#usage-search').setValue('alt')
    await wrapper.get('#usage-search').setValue('neu')
    await flushPromises()
    release()
    await flushPromises()
    expect(wrapper.get('[data-testid="usage-title"] .bc-row-title').text()).toBe('neu')
  })

  it('sucht mit dem gewählten Filter', async () => {
    const { wrapper } = await open()
    calls.length = 0
    await wrapper.findAll('[aria-label="Welche Titel"] button').find((b) => b.text() === 'Alle Titel')!.trigger('click')
    await wrapper.get('#usage-search').setValue('ebbe')
    await flushPromises()
    const last = calls.at(-1)!.url.searchParams
    expect([last.get('show'), last.get('search')]).toEqual(['all', 'ebbe'])
  })

  it('lässt Mitglieder ohne Verwaltungsrecht lesen', async () => {
    const { wrapper } = await open(false)
    expect(wrapper.findAll('[data-testid="usage-title"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="usage-title"] button').exists()).toBe(false)
  })
})
