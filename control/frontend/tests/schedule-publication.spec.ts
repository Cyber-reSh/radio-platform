import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SchedulePublication from '../src/views/station/SchedulePublication.vue'
import { scheduleEmbedCode } from '../src/lib/players'
import type { StationDetail } from '../src/types'

const confirm = vi.hoisted(() => vi.fn(async () => true))
vi.mock('../src/lib/confirm', async (original) => ({ ...(await original<object>()), confirmAction: confirm }))

const station = { slug: 'visador', name: 'Radio "Süd" & Co' } as StationDetail
let current: { public: boolean; url: string; json_url: string; days: number }
let fail: string | null
const requests: { method: string; body: unknown }[] = []

beforeEach(() => {
  current = { public: false, url: 'https://visador.out.radio.test/player/schedule', json_url: 'https://visador.out.radio.test/player/schedule.json', days: 7 }
  fail = null
  requests.length = 0
  confirm.mockClear()
  confirm.mockResolvedValue(true)
  vi.stubGlobal('fetch', vi.fn(async (_url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    const body = init?.body ? JSON.parse(String(init.body)) : null
    requests.push({ method, body })
    if (fail && method === 'PATCH') return new Response(JSON.stringify({ error: { code: 'x', message: fail } }), { status: 403, headers: { 'Content-Type': 'application/json' } })
    if (method === 'PATCH') current = { ...current, public: body.public }
    return new Response(JSON.stringify(current), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
})
afterEach(() => vi.unstubAllGlobals())

async function open(manage = true, empty = false) {
  const wrapper = mount(SchedulePublication, { props: { station, manage, empty } })
  await flushPromises()
  return wrapper
}

describe('Sendeplan für Hörer (#180)', () => {
  it('zeigt Code und Adressen erst, wenn der Plan öffentlich ist', async () => {
    const wrapper = await open()
    expect(wrapper.find('[data-testid="schedule-code"]').exists()).toBe(false)
    await wrapper.get('[data-testid="schedule-public"]').setValue(true)
    await flushPromises()
    expect(requests.at(-1)).toEqual({ method: 'PATCH', body: { public: true } })
    expect(confirm).not.toHaveBeenCalled()
    expect((wrapper.get('[data-testid="schedule-code"]').element as HTMLTextAreaElement).value).toContain('/player/schedule?theme=light"')
    expect(wrapper.get('[data-testid="schedule-link"]').attributes('href')).toBe(`${current.url}?theme=light`)
    expect(wrapper.text()).toContain(current.json_url)
    await wrapper.get('#schedule-theme').setValue('dark')
    expect((wrapper.get('[data-testid="schedule-code"]').element as HTMLTextAreaElement).value).toContain('?theme=dark"')
  })

  it('fragt vor dem Abschalten nach', async () => {
    current.public = true
    const wrapper = await open()
    confirm.mockResolvedValueOnce(false)
    await wrapper.get('[data-testid="schedule-public"]').setValue(false)
    await flushPromises()
    expect(requests.filter((r) => r.method === 'PATCH')).toEqual([])
    expect((wrapper.get('[data-testid="schedule-public"]').element as HTMLInputElement).checked).toBe(true)
    await wrapper.get('[data-testid="schedule-public"]').setValue(false)
    await flushPromises()
    expect(requests.at(-1)).toEqual({ method: 'PATCH', body: { public: false } })
    expect(wrapper.find('[data-testid="schedule-code"]').exists()).toBe(false)
  })

  it('meldet den Grund, wenn das Speichern scheitert, und lässt den Schalter stehen', async () => {
    fail = 'Dafür fehlt dir das Recht. Frag den Sender-Admin.'
    const wrapper = await open()
    await wrapper.get('[data-testid="schedule-public"]').setValue(true)
    await flushPromises()
    expect(wrapper.text()).toContain(fail)
    expect((wrapper.get('[data-testid="schedule-public"]').element as HTMLInputElement).checked).toBe(false)
  })

  it('sperrt den Schalter für das Team und weist auf einen leeren Plan hin', async () => {
    current.public = true
    const wrapper = await open(false, true)
    expect(wrapper.get('[data-testid="schedule-public"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('Noch steht keine Sendung im Plan')
  })

  it('schützt Anführungszeichen im Namen des Senders', () => {
    expect(scheduleEmbedCode('https://a.test/player/schedule', station.name, 'auto')).toBe(
      '<iframe src="https://a.test/player/schedule?theme=auto" title="Sendeplan von Radio &quot;Süd&quot; &amp; Co" style="width:100%;height:600px;border:0" loading="lazy"></iframe>',
    )
  })
})
