import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import ConfirmDialog from '../src/components/ConfirmDialog.vue'
import SwitchField from '../src/components/SwitchField.vue'
import ApplySelect from '../src/components/ApplySelect.vue'
import SourceTab from '../src/views/station/SourceTab.vue'
import StreamsTab from '../src/views/station/StreamsTab.vue'
import TemplatesView from '../src/views/TemplatesView.vue'
import { answerConfirm, confirmAction, confirmState, listenersSentence } from '../src/lib/confirm'
import { restartLines } from '../src/lib/impact'
import { session } from '../src/session'
import type { LiveResponse, StationDetail, StationStream, StreamTemplate } from '../src/types'

enableAutoUnmount(afterEach)

type Call = { method: string; url: string; body: unknown }

/** Antworten je „METHODE pfad“ oder nur je Pfad; alle Aufrufe landen in `calls`. */
function respond(routes: Record<string, unknown>, calls: Call[] = []): Call[] {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const body = routes[`${method} ${url}`] ?? routes[url] ?? {}
    return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
  return calls
}

function live(total: number, perStream: Record<string, number>): LiveResponse {
  return {
    live: { listeners: perStream, listeners_total: total, peak_today: total, source_connected: true, current_title: null, detected_format: null, source_format_mismatch: false, encoder_state: 'running', encoder_restarts: 0, updated_at: new Date().toISOString() },
    streams: Object.entries(perStream).map(([template, listeners]) => ({ template, name: template, listeners })),
    refresh_seconds: 10,
    stale_after_seconds: 30,
  }
}

const station = {
  slug: 'visador', name: 'Visador Radio', enabled: true, source_mode: 'push', source_protocol: 'icecast', pull_url: null,
  source_codec: 'mp3', source_bitrate: 128, alert_emails: [], fallback: null,
} as unknown as StationDetail

const connection = { ingest: { host: 'visador.in.example.org', port: 443, tls: true }, ingest_legacy: { host: 'visador.in-legacy.example.org', port: 8000, tls: false }, ingest_plain_available: true, ingest_plain_allowed: true, direct: null, host: 'ingest.example.org', port: 8005, shoutcast_port: 8006, mount: '/live', user: 'source', password: 'testwert', protocol: 'icecast', source_mode: 'push' }

/** Wartet, bis eine Rückfrage offen ist, und gibt sie zurück. */
async function nextQuestion() {
  await flushPromises()
  expect(confirmState.request).not.toBeNull()
  return confirmState.request!
}

describe('Rückfrage', () => {
  afterEach(() => answerConfirm(false))

  it('liefert die Antwort und beantwortet eine ältere offene Frage mit Abbrechen', async () => {
    const first = confirmAction({ title: 'Erste', lines: [], confirmLabel: 'Ja' })
    const second = confirmAction({ title: 'Zweite', lines: [], confirmLabel: 'Ja' })
    expect(await first).toBe(false)
    expect(confirmState.request?.title).toBe('Zweite')
    answerConfirm(true)
    expect(await second).toBe(true)
    expect(confirmState.request).toBeNull()
  })

  it('nennt die Hörer in Zahlen', () => {
    expect(listenersSentence(0)).toBe('Gerade ist kein Hörer verbunden.')
    expect(listenersSentence(1)).toBe('Gerade ist 1 Hörer verbunden.')
    expect(listenersSentence(42)).toBe('Gerade sind 42 Hörer verbunden.')
    expect(listenersSentence(null)).toContain('nicht bekannt')
    expect(listenersSentence(21, 2)).toBe('Gerade sind 21 Hörer verbunden. Bei 2 Sendern fehlen die Live-Daten, dort können weitere dazukommen.')
    expect(restartLines('Visador Radio', 42)).toEqual([
      'Der Encoder von Visador Radio startet dafür neu.',
      'Gerade sind 42 Hörer verbunden. Sie verlieren dabei kurz den Stream; die meisten Player verbinden sich von selbst neu.',
    ])
    expect(restartLines('Visador Radio', 0)).toEqual(['Der Encoder von Visador Radio startet dafür neu.', 'Gerade ist kein Hörer verbunden.'])
  })

  it('zeigt Titel, Folgen und betroffene Sender; Abbrechen hat den Fokus', async () => {
    const wrapper = mount(ConfirmDialog, { attachTo: document.body })
    const answer = confirmAction({ title: 'Vorlage ändern?', lines: ['Die Encoder dieser 2 Sender starten mit den neuen Werten neu.'], items: ['Radio Lübeck (3 Hörer)', 'wismar.fm (17 Hörer)'], confirmLabel: 'Vorlage ändern' })
    await flushPromises()
    expect(wrapper.get('#confirm-title').text()).toBe('Vorlage ändern?')
    expect(wrapper.findAll('.rp-dialog__items li').map((li) => li.text())).toEqual(['Radio Lübeck (3 Hörer)', 'wismar.fm (17 Hörer)'])
    expect(document.activeElement).toBe(wrapper.get('[data-testid="confirm-cancel"]').element)
    await wrapper.get('[data-testid="confirm-ok"]').trigger('click')
    expect(await answer).toBe(true)
  })

  it('schließt mit Escape wie mit Abbrechen und färbt Entfernen als Gefahr', async () => {
    const wrapper = mount(ConfirmDialog, { attachTo: document.body })
    const answer = confirmAction({ title: 'Weg?', lines: ['Weg.'], confirmLabel: 'Entfernen', tone: 'danger' })
    await flushPromises()
    expect(wrapper.get('[data-testid="confirm-ok"]').classes()).toContain('bc-button--danger')
    await wrapper.get('dialog').trigger('cancel')
    expect(await answer).toBe(false)
  })
})

describe('Schalter', () => {
  it('springt zurück, wenn die Seite die Änderung nicht annimmt', async () => {
    const wrapper = mount(SwitchField, { props: { modelValue: false, label: 'Stream aktiv' } })
    const input = wrapper.get('input')
    await input.setValue(true)
    expect(wrapper.emitted('update:modelValue')).toEqual([[true]])
    expect((input.element as HTMLInputElement).checked).toBe(false)
    await wrapper.setProps({ modelValue: true })
    expect((input.element as HTMLInputElement).checked).toBe(true)
  })

  it('gibt Attribute wie aria-labelledby an die Checkbox weiter (#13)', () => {
    const wrapper = mount(SwitchField, { props: { modelValue: true, label: 'Sender eingeschaltet' }, attrs: { 'aria-labelledby': 'station-enabled-label' } })
    expect(wrapper.get('input').attributes('aria-labelledby')).toBe('station-enabled-label')
    expect(wrapper.get('label').attributes('aria-labelledby')).toBeUndefined()
  })
})

describe('Auswahl mit Übernehmen', () => {
  const options = [{ value: 'redirect', label: 'Weiterleitung' }, { value: 'proxy', label: 'Direkt' }]

  it('speichert erst mit Übernehmen und lässt sich verwerfen', async () => {
    const wrapper = mount(ApplySelect, { props: { modelValue: 'redirect', options, label: 'Auslieferung von MP3' } })
    expect(wrapper.findAll('button')).toHaveLength(0)
    await wrapper.get('select').setValue('proxy')
    expect(wrapper.emitted('apply')).toBeUndefined()
    const [apply, discard] = wrapper.findAll('button')
    expect(apply!.text()).toBe('Übernehmen: Auslieferung von MP3')
    await discard!.trigger('click')
    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('redirect')
    expect(wrapper.findAll('button')).toHaveLength(0)
    await wrapper.get('select').setValue('proxy')
    await wrapper.findAll('button')[0]!.trigger('click')
    expect(wrapper.emitted('apply')).toEqual([['proxy']])
  })
})

describe('Rückfragen mit Folgen in Zahlen', () => {
  beforeEach(() => answerConfirm(false))
  afterEach(() => {
    answerConfirm(false)
    vi.unstubAllGlobals()
  })

  it('fragt vor dem Ändern der Quelle mit den verbundenen Hörern und speichert nur nach Ja', async () => {
    const calls = respond({ '/api/stations/visador/live': live(42, { mp3: 30, 'aac-high': 12 }), '/api/stations/visador/connection': connection })
    const wrapper = mount(SourceTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('#source-bitrate').setValue(192)
    await wrapper.get('form').trigger('submit')
    const question = await nextQuestion()
    expect(question.title).toBe('Zuspielung ändern?')
    expect(question.lines[1]).toContain('Gerade sind 42 Hörer verbunden.')
    answerConfirm(false)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)

    await wrapper.get('form').trigger('submit')
    await nextQuestion()
    answerConfirm(true)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').map((c) => c.body)).toEqual([expect.objectContaining({ source_bitrate: 192 })])
  })

  it('nennt bei abweichendem Format einer abgeholten Quelle die Angabe als Stellschraube (#148)', async () => {
    respond({ '/api/stations/visador/connection': connection })
    const pull = { ...station, source_mode: 'pull', pull_url: 'https://stream.example.org/live.mp3', source_format_mismatch: true, detected_format: '192 kbps' } as StationDetail
    const wrapper = mount(SourceTab, { props: { station: pull, manage: true } })
    await flushPromises()
    const hint = wrapper.get('[data-testid="source-mismatch"]').text()
    expect(hint).toContain('ankommt 192 kbps')
    expect(hint).toContain('Passe die Angabe unten an.')
    expect(hint).not.toContain('Sendeprogramm')
    wrapper.unmount()

    const push = mount(SourceTab, { props: { station: { ...station, source_format_mismatch: true, detected_format: 'AAC, 64 kbps' } as StationDetail, manage: true } })
    await flushPromises()
    expect(push.get('[data-testid="source-mismatch"]').text()).toContain('Passe die Angabe unten an oder stell das Sendeprogramm um.')
  })

  it('zeigt die Adresse der Zuspielung je Sender und die ohne Verschlüsselung', async () => {
    respond({ '/api/stations/visador/connection': connection })
    const wrapper = mount(SourceTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="ingest"]').text()).toContain('visador.in.example.org')
    expect(wrapper.get('[data-testid="ingest"]').text()).toContain('443')
    expect(wrapper.get('[data-testid="ingest-legacy"]').text()).toContain('visador.in-legacy.example.org')
    expect(wrapper.find('[data-testid="shoutcast-ingest-off"]').exists()).toBe(false)
  })

  it('zeigt die Adresse ohne TLS erst, wenn der Sender sie erlaubt, und schaltet sie per Schalter ein (#57)', async () => {
    const off = { ...connection, ingest_legacy: null, ingest_plain_allowed: false }
    const calls = respond({ '/api/stations/visador/connection': off, '/api/stations/visador': {} })
    const wrapper = mount(SourceTab, { props: { station, manage: true } })
    await flushPromises()
    const box = wrapper.get('[data-testid="ingest-legacy"]')
    expect(box.text()).not.toContain('visador.in-legacy.example.org')
    expect(box.text()).toContain('nimmt die Plattform dieses Sendeprogramm nur mit TLS an')
    const toggle = wrapper.get('[data-testid="ingest-plain-switch"] input')
    expect((toggle.element as HTMLInputElement).checked).toBe(false)
    await toggle.setValue(true)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').map((c) => c.body)).toEqual([{ ingest_plain_allowed: true }])
    expect(box.text()).toContain('Das Passwort geht dabei unverschlüsselt über die Leitung')

    // Ohne Eingang ohne TLS auf der Plattform gibt es weder Schalter noch Abschnitt.
    respond({ '/api/stations/visador/connection': { ...off, ingest_plain_available: false } })
    const none = mount(SourceTab, { props: { station, manage: true } })
    await flushPromises()
    expect(none.find('[data-testid="ingest-legacy"]').exists()).toBe(false)
  })

  it('erklärt Shoutcast-Sendeprogramme, wenn ihre Ports nicht offen sind', async () => {
    respond({ '/api/stations/visador/connection': { ...connection, protocol: 'shoutcast' } })
    const wrapper = mount(SourceTab, { props: { station: { ...station, source_protocol: 'shoutcast' }, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="shoutcast-ingest-off"]').text()).toContain('ENCODER_PORTS_PUBLIC')
  })

  it('speichert die Quelle ohne Rückfrage, wenn sich für den Encoder nichts ändert', async () => {
    const calls = respond({ '/api/stations/visador/connection': connection })
    const wrapper = mount(SourceTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request).toBeNull()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1)
  })

  it('nennt beim Abschalten eines Streams dessen Hörer und alle des Senders', async () => {
    const stream = { template: 'aac-high', name: 'AAC-LC 128 kbps', mount: '/visador/aac-high', codec: 'aac', aac_profile: 'lc', bitrate: 128, passthrough: false, enabled: true, delivery_mode: 'redirect', url: '', url_http: '', playlists: { m3u: '', pls: '' }, legacy: { url: '', m3u: '', pls: '' }, shoutcast: false, shoutcast_urls: null, urls: [] } as StationStream
    const calls = respond({ '/api/stations/visador/streams': { streams: [stream] }, '/api/stations/visador/live': live(42, { mp3: 30, 'aac-high': 12 }) })
    const wrapper = mount(StreamsTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('[data-testid="stream-aac-high"] input[type="checkbox"]').setValue(false)
    const question = await nextQuestion()
    expect(question.title).toBe('AAC-LC 128 kbps abschalten?')
    expect(question.lines).toContain('12 Hörer hören gerade genau diesen Stream und bleiben getrennt.')
    expect(question.lines).toContain('Gerade sind 42 Hörer verbunden. Sie verlieren dabei kurz den Stream; die meisten Player verbinden sich von selbst neu.')
    expect(question.tone).toBe('danger')
    answerConfirm(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ url: '/api/stations/visador/streams/aac-high', body: { enabled: false } })
  })

  it('nennt beim Abschalten die Player, die den Stream spielen, und schickt die Bestätigung mit', async () => {
    const base = { mount: '', aac_profile: null, bitrate: 128, passthrough: false, delivery_mode: 'redirect', url: '', url_http: '', playlists: { m3u: '', pls: '' }, legacy: { url: '', m3u: '', pls: '' }, shoutcast: false, shoutcast_urls: null, urls: [] }
    const mp3 = { ...base, template: 'mp3', name: 'MP3 128 kbps', codec: 'mp3', enabled: true, players: ['Seitenleiste', 'Startseite'] } as unknown as StationStream
    const aac = { ...base, template: 'aac-high', name: 'AAC-LC 128 kbps', codec: 'aac', enabled: true, players: [] } as unknown as StationStream
    const calls = respond({ '/api/stations/visador/streams': { streams: [mp3, aac] }, '/api/stations/visador/live': live(0, {}) })
    const wrapper = mount(StreamsTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('[data-testid="stream-mp3"] input[type="checkbox"]').setValue(false)
    let question = await nextQuestion()
    expect(question.items).toEqual(['Seitenleiste', 'Startseite'])
    expect(question.lines.at(-1)).toContain('wechseln danach auf einen anderen')
    answerConfirm(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ enabled: false, confirm_players: true })

    respond({ '/api/stations/visador/streams': { streams: [mp3, { ...aac, enabled: false }] }, '/api/stations/visador/live': live(0, {}) })
    const last = mount(StreamsTab, { props: { station, manage: true } })
    await flushPromises()
    await last.get('[data-testid="stream-mp3"] input[type="checkbox"]').setValue(false)
    question = await nextQuestion()
    expect(question.lines.at(-1)).toContain('bleiben danach stumm')
  })

  it('ändert die Auslieferung erst mit Übernehmen', async () => {
    const stream = { template: 'mp3', name: 'MP3 128 kbps', mount: '/visador/mp3', codec: 'mp3', aac_profile: null, bitrate: 128, passthrough: true, enabled: true, delivery_mode: 'redirect', url: '', url_http: '', playlists: { m3u: '', pls: '' }, legacy: { url: '', m3u: '', pls: '' }, shoutcast: false, shoutcast_urls: null, urls: [] } as StationStream
    const calls = respond({ '/api/stations/visador/streams': { streams: [stream] } })
    const wrapper = mount(StreamsTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('[data-testid="stream-mp3"] select').setValue('proxy')
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)
    await wrapper.get('.rp-apply-select .bc-button').trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ body: { delivery_mode: 'proxy' } })
  })

  it('schaltet Shoutcast ohne Rückfrage und zeigt danach die Shoutcast-Adressen', async () => {
    const base = { template: 'mp3', name: 'MP3 128 kbps', mount: '/visador/mp3', codec: 'mp3', aac_profile: null, bitrate: 128, passthrough: true, enabled: true, delivery_mode: 'redirect', url: 'https://visador.out.example.org/mp3', url_http: 'http://visador.out.example.org/mp3', playlists: { m3u: '', pls: '' }, legacy: { url: 'https://stream.example.org/visador/mp3', m3u: '', pls: '' }, shoutcast: false, shoutcast_urls: null, urls: [] } as StationStream
    const on = { ...base, shoutcast: true, shoutcast_urls: { sid: 1, stream: 'https://visador.out.example.org/;', stream_http: 'http://visador.out.example.org/;', pls: 'https://visador.out.example.org/listen.pls?sid=1', stats: 'https://visador.out.example.org/stats?sid=1', seven: 'https://visador.out.example.org/7.html?sid=1', currentsong: '', played: '' } } as StationStream
    let current = base
    const calls: Call[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ method: init?.method ?? 'GET', url, body: init?.body ? JSON.parse(String(init.body)) : undefined })
      if (init?.method === 'PATCH') current = on
      return new Response(JSON.stringify({ streams: [current] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }))
    const wrapper = mount(StreamsTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.find('[data-testid="shoutcast-mp3"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('https://stream.example.org/visador/mp3')
    const switches = wrapper.findAll('[data-testid="stream-mp3"] input[type="checkbox"]')
    await switches[1]!.setValue(true)
    await flushPromises()
    expect(confirmState.request).toBeNull()
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ url: '/api/stations/visador/streams/mp3', body: { shoutcast: true } })
    expect(wrapper.get('[data-testid="shoutcast-mp3"]').text()).toContain('listen.pls?sid=1')
  })
})

describe('Vorlage ändern', () => {
  const template: StreamTemplate = { id: 't1', slug: 'mp3', name: 'MP3 128 kbps', codec: 'mp3', aac_profile: null, bitrate: 128, samplerate: 44100, channels: 2, passthrough_when_source_matches: true, sort: 30, add_to_new_stations: true, format_label: 'MP3 128 kbps' }

  beforeEach(() => {
    session.user = { id: '1', name: 'mia', email: 'mia@example.org', is_operator: true, memberships: [], second_factor: { enabled: false, recovery_codes_left: 0, setup_required: false } }
  })
  afterEach(() => {
    answerConfirm(false)
    vi.unstubAllGlobals()
  })

  async function editTemplate(calls: Call[]) {
    respond({
      '/api/stream-templates': { templates: [template], mp3_bitrates: { 22050: [96, 128, 144], 44100: [96, 128, 320] } },
      '/api/stream-templates/mp3/impact': { stations: [{ slug: 'luebeck', name: 'Radio Lübeck', listeners: 3 }, { slug: 'wismar', name: 'wismar.fm', listeners: null }], listeners: 3, listeners_unknown: 1 },
    }, calls)
    const wrapper = mount(TemplatesView)
    await flushPromises()
    await wrapper.get('[data-testid="template-edit-mp3"]').trigger('click')
    return wrapper
  }

  it('nennt vor dem Speichern die Sender, die neu starten, mit ihren Hörern', async () => {
    const calls: Call[] = []
    const wrapper = await editTemplate(calls)
    await wrapper.get('#tpl-bitrate').setValue(96)
    await wrapper.get('form').trigger('submit')
    const question = await nextQuestion()
    expect(question.lines[0]).toBe('Die Encoder dieser 2 Sender starten mit den neuen Werten neu.')
    expect(question.lines[1]).toContain('Gerade sind 3 Hörer verbunden. Bei einem Sender fehlen die Live-Daten')
    expect(question.items).toEqual(['Radio Lübeck (3 Hörer)', 'wismar.fm (Hörer unbekannt)'])
    answerConfirm(false)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)
  })

  it('bietet bei MP3 nur die Bitraten an, die es bei der Abtastrate gibt', async () => {
    const wrapper = await editTemplate([])
    const options = () => wrapper.findAll('select#tpl-bitrate option').map((o) => o.attributes('value'))
    expect(options()).toEqual(['96', '128', '320'])
    await wrapper.get('#tpl-bitrate').setValue(320)
    await wrapper.get('#tpl-samplerate').setValue(22050)
    expect(options()).toEqual(['96', '128', '144'])
    // 320 kbps gibt es hier nicht: der nächstliegende Wert steht da und wird auch gespeichert.
    expect((wrapper.get('#tpl-bitrate').element as HTMLSelectElement).value).toBe('144')
    await wrapper.get('#tpl-codec').setValue('aac')
    expect(wrapper.find('input#tpl-bitrate').exists()).toBe(true)
    await wrapper.get('#tpl-bitrate').setValue(100)
    await wrapper.get('#tpl-codec').setValue('mp3')
    expect((wrapper.get('#tpl-bitrate').element as HTMLSelectElement).value).toBe('96')
  })

  it('speichert einen neuen Namen ohne Rückfrage, der Name steht nicht im Skript', async () => {
    const calls: Call[] = []
    const wrapper = await editTemplate(calls)
    await wrapper.get('#tpl-name').setValue('MP3 Standard')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(confirmState.request).toBeNull()
    expect(calls.some((c) => c.url.endsWith('/impact'))).toBe(false)
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ url: '/api/stream-templates/mp3', body: expect.objectContaining({ name: 'MP3 Standard' }) })
  })
})
