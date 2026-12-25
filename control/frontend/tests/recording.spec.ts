import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import RecordingTab from '../src/views/station/RecordingTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { dayRows, excerptSpan, findTime, formatBytes, loadExcerpt, storageForecast, wallTimeAfter, type RecordingDay, type RecordingExcerpt, type RecordingOverview } from '../src/lib/recording'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const DAY = '2026-12-24'

function overview(overrides: Partial<RecordingOverview> = {}): RecordingOverview {
  return {
    enabled: true, stream: null, days: 42, days_default: true, state: { key: 'recording', message: null, since: '2026-12-20T08:00:00+01:00' },
    streams: [
      { template: 'mp3', name: 'MP3', codec: 'mp3', bitrate: 128, bytes_per_day: 1_382_400_000 },
      { template: 'aac-low', name: 'AAC klein', codec: 'aac', bitrate: 48, bytes_per_day: 518_400_000 },
    ],
    used_bytes: 5_000_000_000, free_bytes: 400_000_000_000, oldest_at: '2026-12-20T08:00:00+01:00', recorded_days: ['2026-12-23', DAY],
    limits: { default_days: 42, max_days: 100, station_max_bytes: 100_000_000_000, min_free_bytes: 10_000_000_000, excerpt_max_minutes: 180 },
    ...overrides,
  }
}

function file(hour: string, end: string, name = `file-${hour}`) {
  return { name, from: `${DAY}T${hour}+01:00`, to: `${DAY}T${end}+01:00`, bytes: 57_600_000, codec: 'mp3', url: `/api/stations/visador/recordings/${name}` }
}

const day: RecordingDay = {
  day: DAY,
  files: [file('14:00:00', '14:40:00'), file('14:42:00', '15:00:00'), file('15:00:00', '16:00:00')],
  gaps: [{ from: `${DAY}T14:40:00+01:00`, to: `${DAY}T14:42:00+01:00` }],
}

describe('Rechnungen zum Mitschnitt (#178)', () => {
  it('nennt Größen in GB und MB', () => {
    expect([1_382_400_000, 57_600_000, 900].map(formatBytes)).toEqual(['1,4 GB', '57,6 MB', '1 KB'])
  })

  it('findet zu einer Uhrzeit die Datei und die Stelle darin', () => {
    expect(findTime(day, '14:10')).toEqual({ file: day.files[0], seconds: 600 })
    expect(findTime(day, '15:00:00')).toEqual({ file: day.files[2], seconds: 0 })
    expect(findTime(day, '14:41')).toBeNull()
    expect(findTime(day, '03:00')).toBeNull()
  })

  // Eine Datei vom Vorabend kann um Sekunden in den Tag reichen; 23:30 meint trotzdem den gewählten Tag.
  it('verwechselt den Abend nicht mit dem Vorabend', () => {
    const evening = { ...file('23:00:00', '23:59:59', 'evening') }
    const before = { ...evening, name: 'before', from: '2026-12-23T23:00:00+01:00', to: `${DAY}T00:00:01+01:00` }
    expect(findTime({ day: DAY, files: [before, evening], gaps: [] }, '23:30')?.file.name).toBe('evening')
    expect(findTime({ day: DAY, files: [before], gaps: [] }, '00:00')?.seconds).toBe(3600)
  })

  it('nimmt die Uhrzeit des Senders, egal wo der Browser steht', () => {
    expect(wallTimeAfter(`${DAY}T23:59:50+01:00`, 15.8)).toBe('00:00:05')
  })

  it('legt das Ende auf den Folgetag, wenn es vor dem Beginn liegt', () => {
    expect(excerptSpan(DAY, '14:05', '14:06:30')).toEqual({ from: `${DAY}T14:05:00`, to: `${DAY}T14:06:30` })
    expect(excerptSpan('2026-12-31', '23:55', '00:10')).toEqual({ from: '2026-12-31T23:55:00', to: '2027-01-01T00:10:00' })
  })

  it('sortiert Lücken zwischen die Dateien', () => {
    expect(dayRows(day).map((row) => row.kind)).toEqual(['file', 'gap', 'file', 'file'])
  })

  it('warnt, wenn der Speicher für die Frist nicht reicht', () => {
    expect(storageForecast(overview(), 1_382_400_000, 42)).toEqual({ bytes: 58_060_800_000, warning: null })
    expect(storageForecast(overview(), 1_382_400_000, 90).warning).toContain('nur etwa 72 Tage')
    // Belegt sind schon 5 GB; gebraucht werden noch 53 GB, verfügbar sind 40 GB.
    expect(storageForecast(overview({ free_bytes: 50_000_000_000 }), 1_382_400_000, 42).warning).toContain('50 GB frei')
    expect(storageForecast(overview({ free_bytes: null }), 1_382_400_000, 42).warning).toBeNull()
  })
})

type Call = { method: string; url: URL; body: unknown; range: string | null }
let calls: Call[]
let current: RecordingOverview
let currentDay: RecordingDay
let excerpt: { status: number; body: unknown }
let bytes: (url: URL, range: string) => Response

function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

/** Liefert genau die verlangten Bytes, wie es der Webserver tut. */
function slice(_url: URL, range: string): Response {
  const [from, to] = range.replace('bytes=', '').split('-').map(Number)

  return new Response(new Uint8Array(to! - from! + 1).fill(7), { status: 206, headers: { 'Content-Type': 'audio/mpeg' } })
}

const found: RecordingExcerpt = {
  filename: 'visador_2026-12-24_14-05-00_bis_14-50-00.mp3', content_type: 'audio/mpeg', bytes: 30,
  parts: [{ url: '/api/stations/visador/recordings/a', from_byte: 100, to_byte: 119 }, { url: '/api/stations/visador/recordings/b', from_byte: 0, to_byte: 9 }],
  gaps: [{ from: `${DAY}T14:40:00+01:00`, to: `${DAY}T14:42:00+01:00` }],
}

beforeEach(() => {
  calls = []
  current = overview()
  currentDay = day
  excerpt = { status: 200, body: found }
  bytes = slice
  vi.stubGlobal('fetch', vi.fn(async (address: string, init?: RequestInit) => {
    const range = (init?.headers as Record<string, string> | undefined)?.Range ?? null
    const call = { method: init?.method ?? 'GET', url: new URL(address, 'https://example.org'), body: init?.body ? JSON.parse(String(init.body)) : null, range }
    calls.push(call)
    if (range) return bytes(call.url, range)
    if (call.url.pathname.endsWith('/recording-excerpts')) return json(excerpt.body, excerpt.status)
    if (call.url.pathname.endsWith('/recordings')) return json(currentDay)
    if (call.method === 'PATCH') current = { ...current, ...(call.body as Partial<RecordingOverview>), days: (call.body as { days?: number }).days ?? current.days }

    return json(current)
  }))
  URL.createObjectURL = vi.fn(() => 'blob:excerpt')
  URL.revokeObjectURL = vi.fn()
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined)
})
afterEach(() => {
  answerConfirm(false)
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

async function open(path = '/stations/visador/recording') {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:all(.*)*', component: { template: '<i />' } }] })
  await router.push(path)
  const wrapper = mount(RecordingTab, { props: { station: { slug: 'visador', name: 'Visador Radio' } as StationDetail, manage: true }, global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()

  return { wrapper, router }
}

describe('Ausschnitt laden (#178)', () => {
  it('holt jeden Teil genau und fügt sie aneinander', async () => {
    const steps: number[] = []
    const blob = await loadExcerpt(found, (loaded) => steps.push(loaded), new AbortController().signal)
    expect(calls.map((c) => [c.url.pathname, c.range])).toEqual([['/api/stations/visador/recordings/a', 'bytes=100-119'], ['/api/stations/visador/recordings/b', 'bytes=0-9']])
    expect([blob.size, blob.type, steps.at(-1)]).toEqual([30, 'audio/mpeg', 30])
  })

  it('verwirft einen Ausschnitt, dem Ton fehlt', async () => {
    bytes = () => new Response(new Uint8Array(5), { status: 206 })
    await expect(loadExcerpt(found, () => undefined, new AbortController().signal)).rejects.toThrow('unvollständig')
    bytes = () => new Response(new Uint8Array(500), { status: 200 })
    await expect(loadExcerpt(found, () => undefined, new AbortController().signal)).rejects.toThrow('unvollständig')
  })

  it('nennt den Grund, wenn eine Datei inzwischen gelöscht ist', async () => {
    bytes = () => json({ error: { code: 'not_found', message: 'Diese Datei gibt es im Mitschnitt nicht mehr.' } }, 404)
    await expect(loadExcerpt(found, () => undefined, new AbortController().signal)).rejects.toThrow('gibt es im Mitschnitt nicht mehr')
  })
})

describe('Reiter Mitschnitt (#178)', () => {
  it('zeigt Zustand, Belegung und den jüngsten Tag mit seinen Dateien und Lücken', async () => {
    const { wrapper, router } = await open()
    expect(wrapper.get('[data-testid="recording-state"]').text()).toBe('Mitschnitt läuft')
    expect(wrapper.get('[data-testid="recording-usage"]').text()).toContain('Belegt 5 GB')
    expect(wrapper.get('[data-testid="recording-forecast"]').text()).toBe('Für 42 Tage braucht der Mitschnitt rund 58,1 GB.')
    expect(calls.find((c) => c.url.pathname.endsWith('/recordings'))?.url.search).toBe(`?day=${DAY}`)
    expect(router.currentRoute.value.query.day).toBe(DAY)
    expect(wrapper.findAll('[data-testid="recording-file"]')).toHaveLength(3)
    expect(wrapper.get('[data-testid="recording-gap"]').text()).toBe('Lücke von 14:40:00 bis 14:42:00')
    expect(wrapper.get('a[download]').attributes('href')).toBe('/api/stations/visador/recordings/file-14:00:00?download=1')
  })

  it('springt zu einer Uhrzeit und übernimmt sie als Beginn des Ausschnitts', async () => {
    const { wrapper } = await open(`/stations/visador/recording?day=${DAY}`)
    await wrapper.get('#recording-jump').setValue('14:10:30')
    await wrapper.get('#recording-jump').trigger('submit')
    await flushPromises()
    const audio = wrapper.get('audio').element
    expect(audio.getAttribute('src')).toBe('/api/stations/visador/recordings/file-14:00:00')
    expect(audio.currentTime).toBe(630)
    expect(wrapper.get('[data-testid="recording-clock"]').text()).toBe('14:10:30')
    await wrapper.findAll('[data-testid="recording-player"] button')[0]!.trigger('click')
    expect((wrapper.get('#excerpt-from').element as HTMLInputElement).value).toBe('14:10:30')

    await wrapper.get('#recording-jump').setValue('14:41')
    await wrapper.get('#recording-jump').trigger('submit')
    expect(wrapper.get('#recording-jump-error').text()).toContain('Um 14:41 ist an diesem Tag nichts aufgezeichnet')
  })

  it('lädt einen Ausschnitt herunter und nennt fehlenden Ton', async () => {
    const { wrapper } = await open()
    await wrapper.get('#excerpt-from').setValue('14:05')
    await wrapper.get('#excerpt-to').setValue('14:50')
    await wrapper.get('#excerpt-from').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ from: `${DAY}T14:05:00`, to: `${DAY}T14:50:00` })
    expect(HTMLAnchorElement.prototype.click).toHaveBeenCalledOnce()
    expect(wrapper.text()).toContain('visador_2026-12-24_14-05-00_bis_14-50-00.mp3 ist gespeichert')
    expect(wrapper.text()).toContain('Darin fehlt Ton: 14:40:00 bis 14:42:00.')
  })

  it('zeigt die Meldung der Schnittstelle, wenn der Ausschnitt nicht geht', async () => {
    excerpt = { status: 422, body: { error: { code: 'invalid', message: 'Ein Ausschnitt darf höchstens 180 Minuten lang sein.', fields: { to: 'Höchstens 180 Minuten.' } } } }
    const { wrapper } = await open()
    await wrapper.get('#excerpt-from').setValue('10:00')
    await wrapper.get('#excerpt-to').setValue('18:00')
    await wrapper.get('#excerpt-from').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('höchstens 180 Minuten lang')
    expect(wrapper.get('#excerpt-to-error').text()).toBe('Höchstens 180 Minuten.')
    expect(HTMLAnchorElement.prototype.click).not.toHaveBeenCalled()
  })

  it('fragt vor dem Ausschalten und schaltet erst nach dem Ja', async () => {
    const { wrapper } = await open()
    await wrapper.get('[data-testid="recording-enabled"]').setValue(false)
    expect(confirmState.request?.title).toBe('Mitschnitt ausschalten?')
    answerConfirm(false)
    await flushPromises()
    expect(calls.some((c) => c.method === 'PATCH')).toBe(false)
    await wrapper.get('[data-testid="recording-enabled"]').setValue(false)
    answerConfirm(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ enabled: false })
  })

  it('warnt vor dem Verkürzen der Frist nur, wenn dabei Dateien verschwinden', async () => {
    current = overview({ days: 60, days_default: false, oldest_at: new Date(Date.now() - 50 * 86_400_000).toISOString() })
    const { wrapper } = await open()
    await wrapper.get('#recording-days').setValue(55)
    await wrapper.get('#recording-days').trigger('submit')
    await flushPromises()
    expect(confirmState.request).toBeNull()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ stream: null, days: 55 })

    await wrapper.get('#recording-days').setValue(30)
    await wrapper.get('#recording-days').trigger('submit')
    await flushPromises()
    expect(confirmState.request?.title).toBe('Nur noch 30 Tage aufbewahren?')
  })

  it('schickt ein leeres Feld als Vorgabe der Plattform', async () => {
    current = overview({ days: 60, days_default: false, oldest_at: null })
    const { wrapper } = await open()
    await wrapper.get('#recording-days').setValue('')
    await wrapper.get('#recording-days').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ stream: null, days: null })
  })

  it('zeigt vor dem Einschalten den Speicherbedarf und noch keine Liste', async () => {
    current = overview({ enabled: false, state: { key: 'off', message: null, since: null }, used_bytes: 0, oldest_at: null, recorded_days: [], free_bytes: 45_000_000_000 })
    const { wrapper } = await open()
    expect(wrapper.get('[data-testid="recording-state"]').text()).toBe('Mitschnitt aus')
    expect(wrapper.get('[data-testid="recording-usage"]').text()).toContain('Noch nichts aufgezeichnet.')
    expect(wrapper.get('[data-testid="recording-forecast-warning"]').text()).toContain('45 GB frei')
    expect(wrapper.find('#recording-day').exists()).toBe(false)
  })

  it('erklärt einen gestörten Mitschnitt', async () => {
    current = overview({ state: { key: 'paused', message: 'Auf der Platte ist zu wenig Platz.', since: null } })
    const { wrapper } = await open()
    expect(wrapper.get('[data-testid="recording-state"]').text()).toBe('Mitschnitt pausiert')
    expect(wrapper.get('[data-testid="recording-message"]').text()).toBe('Auf der Platte ist zu wenig Platz.')
    expect(wrapper.get('[data-testid="recording-message"]').classes()).toContain('bc-alert--bad')
  })
})
