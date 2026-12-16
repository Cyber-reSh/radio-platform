import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SoundTab from '../src/views/station/SoundTab.vue'
import SoundMeters from '../src/views/station/SoundMeters.vue'
import SwitchDialog from '../src/views/station/SwitchDialog.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { changedKeys, debounce, describePlan, formatLevel, formatValue, levelPercent, localInputToIso, type SoundParameter, type SoundPlan, type SoundResponse } from '../src/lib/sound'
import type { StationDetail } from '../src/types'

const station = { slug: 'wismar', name: 'wismar.fm' } as unknown as StationDetail

const gain: SoundParameter = { key: 'input_gain', stage: 'input', label: 'Verstärkung', type: 'float', default: 0, description: 'Hebt oder senkt.', min: -12, max: 12, step: 0.5, unit: 'dB', advanced: false }
const ratio: SoundParameter = { ...gain, key: 'limiter_ratio', stage: 'limiter', label: 'Verhältnis', unit: ':1', advanced: true }
const limiter: SoundParameter = { ...gain, key: 'limiter_enabled', stage: 'limiter', label: 'Begrenzer an', type: 'bool', default: true, min: null, max: null, step: null, unit: '' }

function sound(overrides: Partial<SoundResponse['sound']> = {}): SoundResponse {
  return {
    parameters: {
      stages: [{ key: 'input', label: 'Eingang', description: 'Eingang.' }, { key: 'limiter', label: 'Begrenzer', description: 'Spitzen.' }],
      parameters: [gain, limiter, ratio],
      presets: [{ key: 'radio', label: 'Radio', description: 'Ausgewogen.', values: { input_gain: 0, limiter_enabled: true, limiter_ratio: 10 } }],
    },
    sound: {
      enabled: true,
      on_air: { input_gain: 0, limiter_enabled: true, limiter_ratio: 10 },
      draft: { input_gain: 0, limiter_enabled: true, limiter_ratio: 10 },
      on_air_preset: 'radio',
      draft_preset: 'radio',
      pending_draft: false,
      applied_at: null,
      applied_by: null,
      switch_restarts: false,
      plan: null,
      can_edit: true,
      settings: { meter_interval_ms: 60_000, draft_debounce_ms: 200, preview_idle_seconds: 30, preview_max_seconds: 600 },
      ...overrides,
    },
  }
}

const meters = { measuring_seconds: 1, input: { momentary: -18, short: -19, peak: -3 }, air: { processed: 1, momentary: -15, short: -15.5, peak: -1, agc_gain: 2, limiter_gain: -0.5 }, preview: { active: false, clients: 0, processed: true, momentary: null, short: null, peak: null, agc_gain: null, limiter_gain: null } }

type Handler = (method: string, url: string, body: unknown) => unknown
let calls: { method: string; url: string; body: unknown }[] = []

function serve(handler: Handler): void {
  calls = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    const body = init.body ? JSON.parse(String(init.body)) : undefined
    calls.push({ method, url, body })
    const result = handler(method, url, body)
    if (result instanceof Response) return result
    return new Response(JSON.stringify(result), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

describe('Hilfen für den Klang', () => {
  it('formatiert Werte mit Einheit und echtem Minus', () => {
    expect(formatValue(gain, -1.5)).toBe('−1,5 dB')
    expect(formatValue(ratio, 2.5)).toBe('2,5:1')
    expect(formatValue(limiter, false)).toBe('aus')
    expect(formatLevel(-14.04)).toBe('−14,0 LUFS')
    expect(formatLevel(null)).toBe('–')
  })

  it('rechnet Pegel in Balkenbreite und begrenzt sie', () => {
    expect(levelPercent(-30)).toBe(50)
    expect(levelPercent(-90)).toBe(0)
    expect(levelPercent(3)).toBe(100)
    expect(levelPercent(null)).toBe(0)
  })

  it('findet geänderte Regler', () => {
    expect(changedKeys({ a: 1, b: true }, { a: 2, b: true })).toEqual(['a'])
  })

  it('beschreibt Pläne in einem Satz', () => {
    const base = { id: '1', target_enabled: false, run_at: null, window_start: null, deadline: '2026-12-17T05:00:00+01:00', on_deadline: 'cancel', early_when_empty: false, status: 'pending', zero_since: null, created_by: null } as SoundPlan
    expect(describePlan({ ...base, mode: 'no_listeners' })).toContain('Danach entfällt die Umstellung.')
    expect(describePlan({ ...base, mode: 'quietest', run_at: '2026-12-17T03:00:00+01:00', early_when_empty: true })).toContain('Hört vorher niemand zu, schon dann.')
  })

  it('hängt die Zeitzone an die Eingabe des Datumsfelds', () => {
    expect(localInputToIso('2026-12-17T03:00')).toMatch(/^2026-12-17T03:00:00[+-]\d\d:\d\d$/)
    expect(localInputToIso('')).toBeNull()
  })

  it('bündelt Aufrufe und schickt den letzten', () => {
    vi.useFakeTimers()
    const fn = vi.fn()
    const d = debounce(fn, 100)
    d.call(1)
    d.call(2)
    vi.advanceTimersByTime(99)
    expect(fn).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(fn).toHaveBeenCalledExactlyOnceWith(2)
    d.call(3)
    d.flush()
    expect(fn).toHaveBeenLastCalledWith(3)
    vi.useRealTimers()
  })
})

describe('Reiter Klang', () => {
  beforeEach(() => answerConfirm(false))
  afterEach(() => {
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  it('schickt Reglerwerte gebündelt nach der eingestellten Wartezeit', async () => {
    vi.useFakeTimers()
    const state = sound()
    serve((method, url, body) => {
      if (url.endsWith('/meters')) return { meters }
      if (method === 'PUT') return { sound: { ...state.sound, draft: { ...state.sound.draft, ...(body as { values: object }).values } }, notice: null }
      return state
    })
    const wrapper = mount(SoundTab, { props: { station, manage: true } })
    await flushPromises()
    const slider = wrapper.get('[data-testid="slider-input_gain"]')
    await slider.setValue('-3')
    await slider.setValue('-4.5')
    expect(wrapper.get('[data-testid="value-input_gain"]').text()).toBe('−4,5 dB')
    vi.advanceTimersByTime(199)
    expect(calls.filter((c) => c.method === 'PUT')).toHaveLength(0)
    vi.advanceTimersByTime(1)
    await flushPromises()
    const puts = calls.filter((c) => c.method === 'PUT')
    expect(puts).toHaveLength(1)
    expect(puts[0]!.body).toEqual({ values: { input_gain: -4.5 } })
    expect(wrapper.find('[data-testid="stage-input-changed"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="sound-changed"]').text()).toContain('1 Regler weicht')
    wrapper.unmount()
  })

  it('fragt vor dem Übernehmen und nennt die Hörer', async () => {
    const state = sound({ draft: { input_gain: 2, limiter_enabled: true, limiter_ratio: 10 } })
    serve((_method, url) => {
      if (url.endsWith('/meters')) return { meters }
      if (url.endsWith('/live')) return { live: { listeners_total: 3 }, streams: [] }
      if (url.endsWith('/apply')) return { sound: { ...state.sound, on_air: state.sound.draft }, notice: null }
      return state
    })
    const wrapper = mount(SoundTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('[data-testid="sound-apply"]').trigger('click')
    await flushPromises()
    expect(confirmState.request?.lines.join(' ')).toContain('Gerade sind 3 Hörer verbunden.')
    answerConfirm(true)
    await flushPromises()
    expect(calls.some((c) => c.url.endsWith('/apply') && c.method === 'POST')).toBe(true)
    expect(wrapper.get('[data-testid="sound-changed"]').text()).toContain('entspricht der Sendung')
    wrapper.unmount()
  })

  it('zeigt Lesern die Werte ohne Bedienung', async () => {
    serve((_m, url) => (url.endsWith('/meters') ? { meters } : sound({ can_edit: false })))
    const wrapper = mount(SoundTab, { props: { station, manage: false } })
    await flushPromises()
    expect(wrapper.find('[data-testid="sound-apply"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sound-switch"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="slider-input_gain"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('Die Regler ändern Sender-Admins.')
    wrapper.unmount()
  })

  it('zeigt einen geplanten Wechsel und bricht ihn ab', async () => {
    const plan = { id: '1', target_enabled: false, mode: 'at', run_at: '2026-12-17T03:00:00+01:00', window_start: null, deadline: null, on_deadline: 'run', early_when_empty: false, status: 'pending', zero_since: null, created_by: 'Anja' } as SoundPlan
    const state = sound({ plan })
    serve((method, url) => {
      if (url.endsWith('/meters')) return { meters }
      if (method === 'DELETE') return { sound: { ...state.sound, plan: null } }
      return state
    })
    const wrapper = mount(SoundTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="sound-plan"]').text()).toContain('Geplant von Anja.')
    await wrapper.get('[data-testid="plan-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="sound-plan"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('Pegel', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('meldet die Anlaufzeit und zeigt Eingang und Sendung', async () => {
    serve(() => ({ meters }))
    const wrapper = mount(SoundMeters, { props: { slug: 'wismar', intervalMs: 60_000 } })
    await flushPromises()
    expect(wrapper.find('[data-testid="meters-warming"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="meter-air"]').text()).toContain('−15,5 LUFS')
    expect(wrapper.get('[data-testid="meter-preview"]').text()).toContain('läuft nicht')
    wrapper.unmount()
  })

  it('nennt den Grund, wenn der Encoder nicht antwortet', async () => {
    serve(() => new Response(JSON.stringify({ error: { code: 'encoder_unreachable', message: 'Der Encoder antwortet nicht. Prüfe den Dienst encoder.' } }), { status: 503, headers: { 'Content-Type': 'application/json' } }))
    const wrapper = mount(SoundMeters, { props: { slug: 'wismar', intervalMs: 60_000 } })
    await flushPromises()
    expect(wrapper.get('[data-testid="meters-error"]').text()).toContain('Der Encoder antwortet nicht.')
    wrapper.unmount()
  })
})

describe('Umschalten', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('plant zur ruhigsten Zeit erst mit Vorschlag', async () => {
    serve((_method, url) => {
      if (url.includes('/suggestion')) return { suggestion: { at: '2026-12-17T03:00:00+01:00', expected_listeners: 1.5, basis: 'weekday', days: 4 } }
      return { sound: sound().sound, notice: null }
    })
    const wrapper = mount(SwitchDialog, { props: { slug: 'wismar', stationName: 'wismar.fm', target: false, restarts: true, listeners: 2 } })
    await flushPromises()
    expect(wrapper.text()).toContain('startet dafür neu')
    await wrapper.get('[data-testid="mode-quietest"]').setValue()
    await flushPromises()
    expect(wrapper.get('[data-testid="suggestion"]').text()).toContain('erwartet 1,5 Hörer (aus 4 gleichen Wochentagen)')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST')!
    expect(post.body).toMatchObject({ enabled: false, mode: 'quietest', early_when_empty: true })
    expect(wrapper.emitted('done')).toHaveLength(1)
    wrapper.unmount()
  })

  it('sperrt die ruhigste Zeit ohne Hörerverlauf', async () => {
    serve(() => ({ suggestion: null }))
    const wrapper = mount(SwitchDialog, { props: { slug: 'wismar', stationName: 'wismar.fm', target: true, restarts: false, listeners: 0 } })
    await wrapper.get('[data-testid="mode-quietest"]').setValue()
    await flushPromises()
    expect(wrapper.get('[data-testid="suggestion"]').text()).toContain('noch keinen Hörerverlauf')
    expect(wrapper.get('[data-testid="switch-submit"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })
})
