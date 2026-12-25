import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import StatsTab from '../src/views/station/StatsTab.vue'
import { change, formatConcurrent, formatDuration, presetRange, rangeDays, rowLabel, statsParams } from '../src/lib/stats'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const station = { slug: 'visador', name: 'Visador Radio' } as StationDetail
/** Die Hörgewohnheiten prüft habits.spec.ts; hier bleiben sie leer. */
const noHabits = { days: 'all', by: 'device', sessions: 0, typical_duration_seconds: null, hours: [], durations: [], media: [] }

function totals(sessions: number, seconds: number) {
  return {
    sessions, listening_seconds: seconds, listening_hours: seconds / 3600, average_duration_seconds: sessions ? seconds / sessions : null,
    average_concurrent: seconds / 86400, peak_concurrent: sessions ? 3 : 0, listeners: { day: sessions ? 2 : null, week: null, month: null },
    listeners_running: { day: false, week: false, month: false },
  }
}

/** Antwort mitten in einem laufenden Tag: verglichen wird bis 12 Uhr, die Woche läuft noch. */
function respondRunning(): void {
  const running = (sessions: number, seconds: number) => ({
    ...totals(sessions, seconds), listeners: { day: 5, week: 9, month: null }, listeners_running: { day: false, week: true, month: false },
  })
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
    if (String(url).endsWith('/streams')) return json({ streams: [] })
    if (String(url).includes('/stats/habits')) return json(noHabits)
    const group = new URL(String(url), 'http://x').searchParams.get('group')
    const empty = { sessions: null, listening_seconds: null, average_concurrent: null }
    const rows = group === 'weekday'
      ? [{ weekday: 1, hour: 8, ...empty }, { weekday: 1, hour: 9, sessions: 0, listening_seconds: 0, average_concurrent: 0 }, { weekday: 1, hour: 10, sessions: 2, listening_seconds: 3600, average_concurrent: 1 }]
      : group === 'hour' || group === 'day'
        ? [{ period: '2026-12-07', ...empty }, { period: '2026-12-08', sessions: 2, listening_seconds: 3600, average_concurrent: 2 }, { period: '2026-12-09', sessions: 2, listening_seconds: 3600, average_concurrent: 1 }]
        : []
    return json({
      station: 'visador', from: '2026-12-01', to: '2026-12-08', timezone: 'Europe/Berlin', group,
      definitions: { min_session_duration_seconds: 60, session_merge_gap_seconds: 45 },
      totals: running(13, 9000), compared_until: '2026-12-08T12:00:00+01:00', compared: running(12, 7200), previous: running(12, 7200), previous_year: null,
      recorded_since: '2026-01-10', rows,
    })
  }))
}

function respond(sessions: number, comparison = true): string[] {
  const calls: string[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(String(url))
    const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
    if (String(url).includes('/stats/habits')) return json(noHabits)
    if (String(url).endsWith('/streams')) {
      return json({ streams: [{ template: 'aac-high', name: 'AAC hoch', urls: [{ channel: 'web', label: 'Web-Player', url: 'x' }, { channel: 'radiode', label: 'radio.de', url: 'y' }] }] })
    }
    const group = new URL(String(url), 'http://x').searchParams.get('group')
    const rows = group === 'region'
      ? [{ country: 'DE', region: 'Hamburg', sessions, listening_seconds: 3600, share_percent: 75 }]
      : group === 'day' ? [{ period: '2026-12-01', sessions, listening_seconds: 3600, average_concurrent: 0.04 }] : []
    return json({
      station: 'visador', from: '2026-12-01', to: '2026-12-17', timezone: 'Europe/Berlin', group,
      definitions: { min_session_duration_seconds: 90, session_merge_gap_seconds: 45 },
      totals: totals(sessions, sessions * 1800), previous: comparison ? totals(sessions ? 2 : 0, 2400) : null,
      previous_year: comparison ? totals(0, 0) : null, recorded_since: comparison ? '2026-01-10' : '2026-11-30', rows,
    })
  }))
  return calls
}

async function open(path = '/stations/visador/stats') {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stations/:slug/:tab?', component: { template: '<p/>' } }] })
  await router.push(path)
  const wrapper = mount(StatsTab, { props: { station, manage: false }, global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

describe('Statistik', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('rechnet Zeiträume und lässt leere Filter aus der Adresse', () => {
    const today = new Date(2026, 2, 15)
    expect(presetRange('last_month', today)).toEqual({ from: '2026-02-01', to: '2026-02-28' })
    expect(presetRange('last_7', today)).toEqual({ from: '2026-03-09', to: '2026-03-15' })
    expect(presetRange('this_month', today)).toEqual({ from: '2026-03-01', to: '2026-03-15' })
    expect(rangeDays('2026-03-29', '2026-03-30')).toBe(2)
    expect(statsParams({ from: '2026-03-01', to: '2026-03-15', stream: '', channel: 'web' }, 'day')).toBe('from=2026-03-01&to=2026-03-15&channel=web&group=day')
  })

  it('formatiert Vergleiche und kleine Werte lesbar', () => {
    expect(change(110, 100)).toEqual({ text: '+10,0 %', direction: 'up' })
    expect(change(90, 100)).toEqual({ text: '−10,0 %', direction: 'down' })
    expect(change(5, 0)).toBeNull()
    expect(formatConcurrent(0.04)).toBe('0,04')
    expect(formatConcurrent(12.34)).toBe('12,3')
    expect(formatDuration(3725)).toBe('1 Std. 02 Min.')
    expect(rowLabel({ sessions: 1, listening_seconds: 1, channel: 'web' }, 'channel', { web: 'Web-Player' })).toBe('Web-Player')
    expect(rowLabel({ sessions: 1, listening_seconds: 1, city: '', region: '' }, 'city')).toBe('unbekannt')
    expect(rowLabel({ sessions: 1, listening_seconds: 1, site: 'zeitung.test' }, 'site')).toBe('zeitung.test')
    expect(rowLabel({ sessions: 1, listening_seconds: 1, site: '' }, 'site')).toBe('direkt oder unbekannt')
  })

  it('zeigt einen Hinweis, wenn der Zeitraum keine Hördaten hat', async () => {
    respond(0)
    const { wrapper } = await open()
    expect(wrapper.find('[data-testid="stats-empty"]').text()).toBe('Für diesen Zeitraum gibt es noch keine Hördaten.')
    expect(wrapper.find('[data-testid="kpi-sessions"]').exists()).toBe(false)
  })

  it('zeigt statt eines Vergleichs einen Hinweis, wenn die Erfassung den Vorzeitraum nicht abdeckt (#80)', async () => {
    respond(4, false)
    const { wrapper } = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-17')
    expect(wrapper.find('[data-testid="kpi-sessions"] .bc-kpi__value').text()).toBe('4')
    expect(wrapper.find('[data-testid="kpi-listening_hours"]').text()).not.toContain('%')
    expect(wrapper.get('[data-testid="stats-no-comparison"]').text()).toBe('Kein Vergleich mit dem Vorzeitraum: Die Erfassung begann am 30.11.2026.')
    wrapper.unmount()

    respond(4)
    const covered = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-17')
    expect(covered.wrapper.find('[data-testid="stats-no-comparison"]').exists()).toBe(false)
    covered.wrapper.unmount()
  })

  it('vergleicht laufende Zeiträume bis zur selben Uhrzeit und kennzeichnet laufende Wochen (#205)', async () => {
    respondRunning()
    const { wrapper } = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-08')
    const kpi = (key: string) => wrapper.get(`[data-testid="kpi-${key}"]`)
    expect(kpi('sessions').get('.bc-kpi__value').text()).toBe('13')
    expect(kpi('sessions').text()).toContain('±0,0 %')
    expect(wrapper.get('[data-testid="stats-compared-until"]').text()).toBe('Der Zeitraum läuft noch. Verglichen wird bis heute, 12:00 Uhr, mit dem früheren Zeitraum bis zur selben Uhrzeit. Dort fehlen die Sitzungen, die damals noch liefen, denn wer heute gerade zuhört, kommt erst am Ende der Verbindung dazu.')
    expect(kpi('listeners_day').text()).toContain('±0,0 %')
    expect(kpi('listeners_week').text()).toContain('läuft noch')
    expect(kpi('listeners_week').text()).not.toContain('%')
  })

  it('lässt Zeiten ohne Erfassung leer (#206)', async () => {
    respondRunning()
    const { wrapper } = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-08')
    const cells = wrapper.findAll('.rp-week__grid tbody tr')[0]!.findAll('td')
    expect(cells[8]!.attributes('title')).toBe('Montag, 08–09 Uhr: noch nicht erfasst')
    expect(cells[8]!.find('.rp-week__cell--empty').exists()).toBe(true)
    expect(cells[9]!.attributes('title')).toBe('Montag, 09–10 Uhr: 0,00')
    const chart = wrapper.get('.bc-chart')
    expect(chart.get('.bc-chart__line').attributes('points')!.split(' ')).toHaveLength(2)
    expect(wrapper.findAll('.rp-chart-data tbody tr')[0]!.text()).toContain('–')
  })

  it('zeigt Kennzahlen mit Vergleich und filtert nach Stream und Weg', async () => {
    const calls = respond(4)
    const { wrapper, router } = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-17')
    const figures = calls.filter((c) => /\/stats\?/.test(c))
    expect(figures).toHaveLength(3)
    expect(figures.filter((c) => !c.includes('totals=0')), 'Die Kennzahlen rechnet der Server einmal je Ansicht').toHaveLength(1)
    expect(wrapper.find('[data-testid="kpi-sessions"] .bc-kpi__value').text()).toBe('4')
    expect(wrapper.find('[data-testid="kpi-listening_hours"]').text()).toContain('+200,0 %')
    expect(wrapper.text()).toContain('Sitzungen ab 90 Sekunden')
    expect(wrapper.find('.rp-bars').text()).toContain('Hamburg, DE')

    calls.length = 0
    await wrapper.find('#stats-stream').setValue('aac-high')
    await wrapper.find('#stats-channel').setValue('radiode')
    await flushPromises()
    expect(calls.some((c) => c.includes('stream=aac-high') && c.includes('channel=radiode'))).toBe(true)
    expect(router.currentRoute.value.query).toMatchObject({ stream: 'aac-high', channel: 'radiode', from: '2026-12-01' })
    expect(wrapper.find('a[href*="stats.csv"]').attributes('href')).toContain('channel=radiode')
  })
})

