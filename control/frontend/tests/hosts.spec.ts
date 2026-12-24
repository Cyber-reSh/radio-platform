import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import HostsTab from '../src/views/station/HostsTab.vue'
import MigrationTab from '../src/views/station/MigrationTab.vue'
import { answerConfirm, confirmState } from '../src/lib/confirm'
import { breakParts } from '../src/lib/hosts'
import type { HostsResponse, MigrationResponse, StationDetail } from '../src/types'

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail

const hosts: HostsResponse = {
  hosts: [
    { id: 'h1', host: 'listen.visador.example', dns_ok: true, dns_message: 'listen.visador.example zeigt per CNAME auf stream.radio.example.', dns_checked_at: '2026-12-16T10:00:00+01:00', tls_method: 'http', tls_ok: true, tls_message: 'Das Zertifikat kommt über HTTP.', ready: true, records: [{ name: 'listen.visador.example', type: 'CNAME', value: 'stream.radio.example' }] },
    { id: 'h2', host: 'radio.visador.example', dns_ok: false, dns_message: 'radio.visador.example zeigt auf 198.51.100.7. Das ist nicht die Plattform.', dns_checked_at: '2026-12-16T10:00:00+01:00', tls_method: 'http', tls_ok: false, tls_message: null, ready: false, records: [{ name: 'radio.visador.example', type: 'CNAME', value: 'stream.radio.example' }] },
  ],
  aliases: [
    { id: 'a1', host: 'listen.visador.example', port: 8040, path: '/visador.mp3', target_kind: 'stream', stream: 'mp3', status_format: null },
    { id: 'a2', host: null, port: 8040, path: '/7.html', target_kind: 'status', stream: null, status_format: 'shoutcast-7' },
  ],
  legacy_ports: [8040],
  platform_host: 'stream.radio.example',
  platform_ips: [],
  status_formats: ['shoutcast-7', 'currentsong', 'icecast-json', 'played-html'],
  tls_methods: ['http'],
}

const migration: MigrationResponse = {
  items: [
    { id: 'm1', label: 'TuneIn', url: null, kind: 'directory', kind_label: 'Verzeichnis', note: null, switched: false, switched_at: null },
    { id: 'm2', label: 'Website', url: 'https://www.visador.example', kind: 'website', kind_label: 'Website', note: 'Player im Kopf', switched: true, switched_at: '2026-12-16T10:00:00+01:00' },
  ],
  kinds: [{ key: 'website', label: 'Website' }, { key: 'directory', label: 'Verzeichnis' }],
  summary: { total: 2, switched: 1 },
}

const streams = { streams: [{ template: 'mp3', name: 'MP3 128' }] }

function respond(routes: Record<string, unknown>, calls: { method: string; url: string; body: unknown }[] = []): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const body = routes[`${method} ${url}`] ?? routes[url]
    return new Response(JSON.stringify(body ?? {}), { status: method === 'POST' ? 201 : 200, headers: { 'Content-Type': 'application/json' } })
  }))
}

describe('Domains', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('warnt, solange der Eintrag einer erreichbaren Domain fehlt (Issue 191)', async () => {
    const missing = { ...hosts.hosts[0]!, dns_misses: 2, dns_message: 'Der Eintrag fehlt. Die Domain bleibt vorerst erreichbar.' }
    respond({ '/api/stations/visador/hosts': { ...hosts, hosts: [missing] }, '/api/stations/visador/streams': streams })
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('.rp-status--warn').attributes('title')).toBe('Eintrag fehlt, Domain noch erreichbar')
    expect(wrapper.text()).toContain('Die Domain bleibt vorerst erreichbar.')
    // Die nötigen Einträge stehen wieder da, damit der Sender sie anlegen kann.
    expect(wrapper.find('[data-testid="records-h1"]').exists()).toBe(true)
  })

  it('zeigt jeden DNS-Eintrag mit Art, Name und einem Wert zum Kopieren (#195)', async () => {
    const writeText = vi.fn(async () => undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    const records = [
      { name: 'listen.radio-beispiel.example', type: 'CNAME', value: 'stream.radio.example' },
      { name: '_radio-verify.listen.radio-beispiel.example', type: 'TXT', value: 'radio-verify=0123456789abcdef' },
    ]
    respond({ '/api/stations/visador/hosts': { ...hosts, hosts: [{ ...hosts.hosts[1]!, records }] }, '/api/stations/visador/streams': streams })
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    const list = wrapper.get('[data-testid="records-h2"]')
    expect(list.findAll('dt').map((x) => x.text())).toEqual(records.map((r) => `${r.type} ${r.name}`))
    expect(list.findAll('dd code').map((x) => x.text())).toEqual(records.map((r) => r.value))
    await list.get('button[title="TXT-Wert für _radio-verify.listen.radio-beispiel.example kopieren"]').trigger('click')
    expect(writeText).toHaveBeenCalledWith('radio-verify=0123456789abcdef')
  })

  it('nennt beim Entfernen einer Domain die Player darauf und schickt die Bestätigung mit (Issue 192)', async () => {
    const calls: { method: string; url: string; body: unknown }[] = []
    const used = { ...hosts.hosts[0]!, players: ['Seitenleiste'] }
    respond({ '/api/stations/visador/hosts': { ...hosts, hosts: [used, hosts.hosts[1]!] }, '/api/stations/visador/streams': streams }, calls)
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    for (const [host, items, url] of [
      ['listen.visador.example', ['Seitenleiste'], '/api/stations/visador/hosts/h1?confirm_players=1'],
      ['radio.visador.example', [], '/api/stations/visador/hosts/h2'],
    ] as const) {
      await wrapper.findAll('button').find((b) => b.text().includes(`${host} entfernen`) || b.attributes('title')?.includes(`${host} entfernen`))!.trigger('click')
      await flushPromises()
      expect(confirmState.request?.items).toEqual(items)
      expect(confirmState.request?.lines.some((line) => line.includes('neuen Code'))).toBe(items.length > 0)
      answerConfirm(true)
      await flushPromises()
      expect(calls.filter((c) => c.method === 'DELETE').at(-1)?.url).toBe(url)
    }
  })

  it('zeigt DNS-Prüfung und Altadressen mit ihrem Ziel', async () => {
    respond({ '/api/stations/visador/hosts': hosts, '/api/stations/visador/streams': streams })
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    const text = wrapper.text()
    expect(text).toContain('CNAME auf stream.radio.example')
    expect(text).toContain('zeigt auf 198.51.100.7')
    expect(wrapper.findAll('.rp-status--ok').length).toBe(1)
    // Fehlendes DNS ist nach dem Eintragen der Normalfall: gelb, „wartet auf DNS“ (#12)
    expect(wrapper.findAll('.rp-status--warn').length).toBe(1)
    expect(wrapper.findAll('.rp-status--error').length).toBe(0)
    expect(wrapper.get('.rp-status--warn').attributes('title')).toBe('Wartet auf DNS')
    expect(text).toContain('listen.visador.example:8040/visador.mp3')
    expect(text).toContain('Stream MP3 128')
    expect(text).toContain('*:8040/7.html')
    expect(text).toContain('Shoutcast-Status (7.html)')
  })

  it('meldet eine neue Domain ohne DNS als Hinweis in Gelb und mit DNS als Erfolg (#12)', async () => {
    const pending = { id: 'h9', host: 'radio.visador.example', dns_ok: false, dns_message: 'Für radio.visador.example gibt es noch keinen DNS-Eintrag. Lege beim Anbieter der Domain einen CNAME auf stream.radio.example an.', dns_checked_at: null, tls_method: 'http', tls_ok: false, tls_message: null, ready: false, records: [] }
    respond({ '/api/stations/visador/hosts': hosts, '/api/stations/visador/streams': streams, 'POST /api/stations/visador/hosts': pending })
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('#host-name').setValue('radio.visador.example')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const message = wrapper.get('[data-testid="hosts-message"]')
    expect(message.classes()).toContain('bc-alert--warn')
    expect(message.text()).toContain('wartet auf DNS')
    expect(message.text()).toContain('CNAME auf stream.radio.example')

    respond({ '/api/stations/visador/hosts': hosts, '/api/stations/visador/streams': streams, 'POST /api/stations/visador/hosts': { ...pending, dns_ok: true, tls_ok: true, ready: true } })
    await wrapper.get('#host-name').setValue('radio.visador.example')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[data-testid="hosts-message"]').classes()).toContain('bc-alert--ok')
  })

  it('schickt eine Altadresse ohne Domain mit Port und Pfad', async () => {
    const calls: { method: string; url: string; body: unknown }[] = []
    respond({
      '/api/stations/visador/hosts': hosts,
      '/api/stations/visador/streams': streams,
      'POST /api/stations/visador/aliases': { id: 'a3', host: null, port: 8040, path: '/', target_kind: 'stream', stream: 'mp3', status_format: null },
    }, calls)
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('#alias-port').setValue('8040')
    await wrapper.get('#alias-path').setValue('/;')
    await wrapper.get('form.rp-stack').trigger('submit')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST')
    expect(post?.body).toEqual({ host: null, port: 8040, path: '/;', target_kind: 'stream', stream: 'mp3', status_format: null })
    expect(wrapper.text()).toContain('Die bisherige Adresse *:8040/ führt jetzt zu: Stream MP3 128.')
  })

  it('zeigt fehlende Einträge und wechselt den Weg zum Zertifikat', async () => {
    const calls: { method: string; url: string; body: unknown }[] = []
    const waiting = {
      ...hosts.hosts[0], id: 'h3', host: 'radio.kunde.de', tls_method: 'dns-alias', tls_ok: false, ready: false,
      tls_message: 'Für das Zertifikat fehlt der Eintrag _acme-challenge.radio.kunde.de als CNAME auf radio-kunde-de.acme.radio.example.',
      records: [
        { name: 'radio.kunde.de', type: 'CNAME', value: 'stream.radio.example' },
        { name: '_acme-challenge.radio.kunde.de', type: 'CNAME', value: 'radio-kunde-de.acme.radio.example' },
      ],
    }
    respond({
      '/api/stations/visador/hosts': { ...hosts, hosts: [hosts.hosts[0], waiting], tls_methods: ['http', 'dns-alias'] },
      '/api/stations/visador/streams': streams,
      'PATCH /api/stations/visador/hosts/h3': { ...waiting, tls_method: 'http', tls_ok: true, ready: true, tls_message: 'Das Zertifikat kommt über HTTP.' },
    }, calls)
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    const records = wrapper.get('[data-testid="records-h3"]').text()
    expect(records).toContain('_acme-challenge.radio.kunde.de')
    expect(records).toContain('radio-kunde-de.acme.radio.example')
    expect(wrapper.find('[data-testid="records-h1"]').exists()).toBe(false)
    expect(wrapper.get('.rp-status--warn').attributes('title')).toBe('Wartet auf den Eintrag für das Zertifikat')
    expect(wrapper.find('#host-tls').exists()).toBe(true)

    await wrapper.get('#tls-h3').setValue('http')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ tls_method: 'http' })
    expect(wrapper.find('[data-testid="records-h3"]').exists()).toBe(false)
  })

  it('bietet ohne Alias-Zone nur HTTP an', async () => {
    respond({ '/api/stations/visador/hosts': hosts, '/api/stations/visador/streams': streams })
    const wrapper = mount(HostsTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.find('#host-tls').exists()).toBe(false)
    expect(wrapper.find('#tls-h1').exists()).toBe(false)
  })

  it('zeigt dem Team keine Formulare', async () => {
    respond({ '/api/stations/visador/hosts': hosts, '/api/stations/visador/streams': streams })
    const wrapper = mount(HostsTab, { props: { station, manage: false } })
    await flushPromises()
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.findAll('button').filter((b) => !b.text().endsWith('kopieren'))).toEqual([])
  })
})

describe('Umbruch von Adressen', () => {
  it('bricht nur nach Punkt, Doppelpunkt und Schrägstrich um', () => {
    expect(breakParts('listen.visador.example:8040/visador.mp3')).toEqual(['listen.', 'visador.', 'example:', '8040/', 'visador.', 'mp3'])
    expect(breakParts('*:8040/')).toEqual(['*:', '8040/'])
  })
})

describe('Umzug', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('zeigt Fortschritt als Balken und den Zustand jeder Stelle', async () => {
    respond({ '/api/stations/visador/migration-items': migration })
    const wrapper = mount(MigrationTab, { props: { station, manage: true } })
    await flushPromises()
    expect(wrapper.get('[data-testid="migration-progress"]').text()).toBe('1 von 2 umgestellt')
    const bar = wrapper.get('[role="progressbar"]')
    expect(bar.attributes('aria-valuenow')).toBe('50')
    expect(bar.attributes('aria-label')).toBe('1 von 2 umgestellt')
    expect(bar.classes()).toContain('bc-progress--warn')
    expect(wrapper.findAll('tbody .rp-status--warn').length).toBe(1)
    expect(wrapper.findAll('tbody .rp-status--ok').length).toBe(1)
    // Die DNS-Prüfung der eigenen Domains steht im selben Reiter direkt darüber und fragt der Umzug nicht noch einmal ab.
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('meldet einen Fehler beim Abhaken an der Liste, das Formular für neue Stellen bleibt ohne Meldung (#13)', async () => {
    respond({ '/api/stations/visador/migration-items': migration })
    const wrapper = mount(MigrationTab, { props: { station, manage: true } })
    await flushPromises()
    vi.mocked(fetch).mockResolvedValueOnce(new Response(JSON.stringify({ error: { code: 'not_found', message: 'Diese Stelle gibt es nicht mehr. Lade die Seite neu.' } }), { status: 404, headers: { 'Content-Type': 'application/json' } }))
    await wrapper.get('tbody input[type="checkbox"]').setValue(true)
    await flushPromises()
    const alerts = wrapper.findAll('.bc-alert')
    expect(alerts).toHaveLength(1)
    expect(alerts[0]!.text()).toContain('Stelle nicht geändert')
    expect(wrapper.get('form').find('.bc-alert').exists()).toBe(false)
  })
})
