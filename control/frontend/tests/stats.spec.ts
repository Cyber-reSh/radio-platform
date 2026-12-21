import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import StatsTab from '../src/views/station/StatsTab.vue'
import { change, formatConcurrent, formatDuration, presetRange, rangeDays, rowLabel, statsParams } from '../src/lib/stats'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const station = { slug: 'visador', name: 'Visador Radio' } as StationDetail

function totals(sessions: number, seconds: number) {
  return {
    sessions, listening_seconds: seconds, listening_hours: seconds / 3600, average_duration_seconds: sessions ? seconds / sessions : null,
    average_concurrent: seconds / 86400, peak_concurrent: sessions ? 3 : 0, listeners: { day: sessions ? 2 : null, week: null, month: null },
  }
}

function respond(sessions: number, comparison = true): string[] {
  const calls: string[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(String(url))
    const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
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

  it('zeigt Kennzahlen mit Vergleich und filtert nach Stream und Weg', async () => {
    const calls = respond(4)
    const { wrapper, router } = await open('/stations/visador/stats?from=2026-12-01&to=2026-12-17')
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

