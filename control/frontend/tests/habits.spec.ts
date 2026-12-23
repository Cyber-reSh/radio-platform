import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import ListeningHabits from '../src/components/ListeningHabits.vue'
import { axisCeiling, axisLabel, hourSpan, type HabitsResponse } from '../src/lib/stats'

enableAutoUnmount(afterEach)

const hours = (seconds: Record<number, number>): number[] => Array.from({ length: 24 }, (_, hour) => seconds[hour] ?? 0)

function habits(sessions = 4): HabitsResponse {
  return {
    station: 'visador', from: '2026-12-01', to: '2026-12-07', days: 'all', by: 'device', sessions, typical_duration_seconds: sessions ? 2100 : null,
    hours: Array.from({ length: 24 }, (_, hour) => hour === 23
      ? { hour, sessions: null, listening_seconds: null, average_concurrent: null, typical_duration_seconds: null }
      : { hour, sessions: hour === 7 ? 2 : 0, listening_seconds: hour === 7 ? 2400 : 0, average_concurrent: hour === 7 ? 0.1 : 0, typical_duration_seconds: hour === 7 ? 2100 : null }),
    durations: [
      { duration: 'unter 5 Min.', sessions, sessions_percent: 25, listening_seconds: 120 },
      { duration: 'ab 5 Min.', sessions: 3, sessions_percent: 75, listening_seconds: 11400 },
    ],
    media: sessions ? [
      { medium: 'Smart Speaker', others: 0, sessions: 1, listening_seconds: 7200, share_percent: 54.1, typical_duration_seconds: 7200, strongest_hour: 17, hours: hours({ 17: 3600, 18: 3600 }) },
      { medium: '', others: 0, sessions: 0, listening_seconds: 1800, share_percent: 13.5, typical_duration_seconds: null, strongest_hour: 0, hours: hours({ 0: 1800 }) },
      { medium: null, others: 2, sessions: 3, listening_seconds: 4320, share_percent: 32.4, typical_duration_seconds: 600, strongest_hour: 7, hours: hours({ 7: 4320 }) },
    ] : [],
  }
}

async function open(answer: (url: URL) => HabitsResponse | Response = () => habits(), path = '/stations/visador/stats') {
  const calls: URL[] = []
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const at = new URL(String(url), 'http://x')
    calls.push(at)
    const body = answer(at)

    return body instanceof Response ? body : new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stations/:slug/:tab?', component: { template: '<p/>' } }] })
  await router.push(path)
  const wrapper = mount(ListeningHabits, {
    props: { slug: 'visador', query: { from: '2026-12-01', to: '2026-12-07', stream: '', channel: 'web' }, names: { channel: { web: 'Web-Player' }, stream: { mp3: 'MP3 Standard' } } },
    global: { plugins: [router] },
  })
  await flushPromises()

  return { wrapper, router, calls }
}

describe('Hörgewohnheiten', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('beantwortet wann, wie lange und worüber auf einen Blick', async () => {
    const { wrapper, calls } = await open()
    expect(calls[0]!.pathname + calls[0]!.search).toBe('/api/stations/visador/stats/habits?from=2026-12-01&to=2026-12-07&channel=web&days=all&by=device')
    expect(wrapper.get('[data-testid="habit-hour"]').text()).toContain('07–08 Uhr')
    expect(wrapper.get('[data-testid="habit-duration"]').text()).toContain('35 Min. 00 Sek.')
    expect(wrapper.get('[data-testid="habit-medium"]').text()).toContain('Smart Speaker')
    expect(wrapper.get('[data-testid="habit-medium"]').text()).toContain('54,1 %')
  })

  it('zeigt die Uhrzeiten als Säulen und lässt nicht erfasste Stunden leer', async () => {
    const { wrapper } = await open()
    const slots = wrapper.findAll('.rp-hours__slot')
    expect(slots).toHaveLength(24)
    expect(slots[7]!.attributes('title')).toBe('07–08 Uhr: 0,10 gleichzeitig, 2 Sitzungen begonnen, typische Hördauer 35 Min. 00 Sek.')
    expect(slots[7]!.get('.rp-hours__bar').attributes('style')).toContain('height: 100%')
    expect(slots[23]!.attributes('title')).toBe('23–00 Uhr: noch nicht erfasst')
    expect(slots[23]!.find('.rp-hours__bar').exists()).toBe(false)
    expect(wrapper.findAll('.rp-chart-data tbody tr')[7]!.text()).toContain('35 Min. 00 Sek.')
  })

  it('zeigt Dauer und Medien als Tabelle, Unbekanntes und Weitere beim Namen', async () => {
    const { wrapper } = await open()
    const [durations, media] = wrapper.findAll('table.rp-bars')
    expect(durations!.findAll('tbody tr')[1]!.text()).toContain('ab 5 Min.')
    expect(durations!.findAll('tbody tr')[1]!.text()).toContain('75,0 %')
    expect(media!.findAll('tbody .bc-row-title').map((cell) => cell.text())).toEqual(['Smart Speaker', 'unbekannt', 'Weitere (2)'])
    expect(media!.findAll('tbody tr')[0]!.text()).toContain('17–18 Uhr')
    const cells = wrapper.findAll('.rp-week__grid tbody tr')[0]!.findAll('td')
    expect(cells[17]!.attributes('title')).toBe('Smart Speaker, 17–18 Uhr: 1,0 Hörstunden')
  })

  it('wechselt Tage und Medium, merkt sich beides in der Adresse und in den Downloads', async () => {
    const { wrapper, router, calls } = await open()
    await wrapper.findAll('.rp-segment button').find((button) => button.text() === 'Wochenende')!.trigger('click')
    await wrapper.get('#habits-by').setValue('channel')
    await flushPromises()
    expect(calls.at(-1)!.search).toBe('?from=2026-12-01&to=2026-12-07&channel=web&days=weekend&by=channel')
    expect(router.currentRoute.value.query).toMatchObject({ days: 'weekend', by: 'channel' })
    const links = wrapper.findAll('a[download]').map((link) => link.attributes('href'))
    expect(links).toHaveLength(4)
    expect(links.every((link) => link!.startsWith('/api/stations/visador/stats/habits.csv?from=2026-12-01') && link!.includes('days=weekend&by=channel&table='))).toBe(true)
  })

  it('öffnet eine gemerkte Ansicht', async () => {
    const { calls } = await open(() => habits(), '/stations/visador/stats?days=workdays&by=stream')
    expect(calls).toHaveLength(1)
    expect(calls[0]!.search).toContain('days=workdays&by=stream')
  })

  it('sagt, wenn an den gewählten Tagen niemand gehört hat', async () => {
    const { wrapper } = await open(() => habits(0))
    expect(wrapper.get('[data-testid="habits-empty"]').text()).toBe('An diesen Tagen hat im gewählten Zeitraum niemand gehört. Wähle andere Tage oder einen längeren Zeitraum.')
    expect(wrapper.find('.rp-hours').exists()).toBe(false)
  })

  it('zeigt einen Fehler mit Grund', async () => {
    const { wrapper } = await open(() => new Response(JSON.stringify({ error: { code: 'invalid_input', message: 'Der Zeitraum umfasst 500 Tage, erlaubt sind höchstens 400.' } }), { status: 422, headers: { 'Content-Type': 'application/json' } }))
    expect(wrapper.text()).toContain('Der Zeitraum umfasst 500 Tage')
  })
})

describe('Achse und Uhrzeit', () => {
  it('rundet die Achse auf', () => {
    expect([0, 0.1, 0.7, 3, 10.9, 24].map(axisCeiling)).toEqual([1, 0.1, 0.8, 3, 15, 25])
  })
  it('beschriftet auch halbe Schritte genau', () => {
    expect([7.5, 12.5, 0.005, 1250, 0].map(axisLabel)).toEqual(['7,5', '12,5', '0,005', '1.250', '0'])
  })
  it('nennt die Stunde als Spanne', () => {
    expect([hourSpan(7), hourSpan(23)]).toEqual(['07–08 Uhr', '23–00 Uhr'])
  })
})
