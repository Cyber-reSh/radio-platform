import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, onMounted } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import StationView from '../src/views/StationView.vue'
import { session } from '../src/session'
import { pageCrumbs } from '../src/lib/crumbs'
import { legacyStationTabPath } from '../src/lib/stationTabs'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const mounted: string[] = []

/** Ersetzt einen Reiter durch einen Platzhalter, der festhält, für welchen Sender er aufgebaut wurde. */
function part(name: string) {
  return defineComponent({
    name,
    props: { station: { type: Object, required: true }, manage: Boolean },
    setup(props) {
      onMounted(() => mounted.push(`${name}:${(props.station as StationDetail).slug}`))
      return () => h('p', { 'data-part': name }, (props.station as StationDetail).slug)
    },
  })
}

const stubs = Object.fromEntries(['LiveTab', 'SourceTab', 'StreamsTab', 'RelaysTab', 'HostsTab', 'MigrationTab', 'TeamTab', 'GeneralTab', 'SoundTab', 'StatsTab', 'VideoTab', 'ProgrammeTab', 'ReportsTab', 'UsageReportTab', 'RecordingTab'].map((n) => [n, part(n)]))

function station(slug: string, name: string): StationDetail {
  return {
    slug, name, enabled: true, source_mode: 'push', streams: 2,
    source_protocol: 'icecast', pull_url: null, source_codec: 'mp3', source_bitrate: 128, source_format_mismatch: false,
    detected_format: null, harbor_port: 8005, alert_emails: [], fallback: null,
  } as StationDetail
}

const stations: Record<string, StationDetail> = { visador: station('visador', 'Visador Radio'), luebeck: station('luebeck', 'Radio Lübeck') }

function respond(): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const slug = String(url).split('/').pop() ?? ''
    const body = stations[slug]
    return body
      ? new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
      : new Response(JSON.stringify({ error: { code: 'not_found', message: 'Diesen Sender gibt es nicht. Prüfe die Adresse oder öffne die Senderliste.' } }), { status: 404, headers: { 'Content-Type': 'application/json' } })
  }))
}

function login(role: 'operator' | 'station_admin' | 'station_viewer'): void {
  session.loaded = true
  session.meta = { spam_folder_notice: 'Spam', version: '1.2.3', platform_name: 'Funkhaus Nord', platform_host: 'stream.example.org', ingest_host: 'ingest.example.org' }
  session.user = {
    id: '1', name: 'mia', email: 'mia@example.org', is_operator: role === 'operator',
    memberships: role === 'operator' ? [] : [{ station: 'visador', role }],
  } as typeof session.user
}

async function open(path: string): Promise<{ router: Router; wrapper: ReturnType<typeof mount> }> {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stations/:slug/:tab?', component: StationView }, { path: '/stations', component: { template: '<p/>' } }] })
  await router.push(path)
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router], stubs } })
  await flushPromises()
  return { router, wrapper }
}

function tabLabels(wrapper: ReturnType<typeof mount>): string[] {
  return wrapper.findAll('[data-testid="station-tabs"] a').map((a) => a.text())
}

describe('Senderseite', () => {
  beforeEach(() => {
    mounted.length = 0
    pageCrumbs.value = null
    respond()
  })
  afterEach(() => vi.unstubAllGlobals())

  it('öffnet mit Live und ordnet die Reiter nach Häufigkeit', async () => {
    login('operator')
    const { wrapper } = await open('/stations/visador')
    expect(tabLabels(wrapper)).toEqual(['Live', 'Statistik', 'Sendeplan', 'Mediadaten', 'Sendemeldung', 'Mitschnitt', 'Zuspielung', 'Hörer-Streams', 'Klang', 'Adressen', 'Player', 'Video', 'Team', 'Allgemein'])
    expect(wrapper.get('[aria-current="page"]').text()).toBe('Live')
    expect(wrapper.findAll('[data-part]').map((p) => p.attributes('data-part'))).toEqual(['LiveTab'])
  })

  it('teilt die Reiter in „Im Betrieb“ und „Einrichtung“ und zeigt Verwaltern die Einrichtungsliste', async () => {
    login('operator')
    const { wrapper } = await open('/stations/visador')
    expect(wrapper.findAll('.rp-tab-group').map((g) => g.text())).toEqual(['Im Betrieb', 'Einrichtung'])
    expect(wrapper.get('a[aria-current="page"]').attributes('aria-label')).toBe('Im Betrieb: Live')
    expect(wrapper.find('[data-testid="setup-checklist"]').exists()).toBe(true)
  })

  it('zeigt Mitgliedern ohne Verwaltungsrecht weder Team noch Weitergabe noch Mitschnitt', async () => {
    login('station_viewer')
    const { wrapper, router } = await open('/stations/visador')
    expect(tabLabels(wrapper)).toEqual(['Live', 'Statistik', 'Sendeplan', 'Mediadaten', 'Sendemeldung', 'Zuspielung', 'Hörer-Streams', 'Klang', 'Adressen', 'Player', 'Video', 'Allgemein'])
    expect(wrapper.find('[data-testid="setup-checklist"]').exists()).toBe(false)
    await router.push('/stations/visador/streams')
    await flushPromises()
    expect(wrapper.findAll('[data-part]').map((p) => p.attributes('data-part'))).toEqual(['StreamsTab'])
  })

  it('fasst Streams mit Weitergabe und Domains mit Umzug zusammen', async () => {
    login('station_admin')
    const { wrapper, router } = await open('/stations/visador/streams')
    expect(wrapper.findAll('[data-part]').map((p) => p.attributes('data-part'))).toEqual(['StreamsTab', 'RelaysTab'])
    await router.push('/stations/visador/addresses')
    await flushPromises()
    expect(wrapper.findAll('[data-part]').map((p) => p.attributes('data-part'))).toEqual(['HostsTab', 'MigrationTab'])
    expect(wrapper.get('[aria-current="page"]').text()).toBe('Adressen')
  })

  it('baut den Reiter beim Wechsel des Senders neu auf (#10)', async () => {
    login('operator')
    const { wrapper, router } = await open('/stations/visador/streams')
    await router.push('/stations/luebeck/streams')
    await flushPromises()
    expect(mounted).toEqual(['StreamsTab:visador', 'RelaysTab:visador', 'StreamsTab:luebeck', 'RelaysTab:luebeck'])
    expect(wrapper.get('[data-part="StreamsTab"]').text()).toBe('luebeck')
    expect(pageCrumbs.value).toEqual([{ label: 'Sender', to: '/stations' }, { label: 'Radio Lübeck' }])
  })

  it('setzt den Pfad in der Kopfzeile und den Fenstertitel mit Reiter und Sender', async () => {
    login('operator')
    const { router } = await open('/stations/visador')
    expect(pageCrumbs.value).toEqual([{ label: 'Sender', to: '/stations' }, { label: 'Visador Radio' }])
    await router.push('/stations/visador/source')
    await flushPromises()
    expect(document.title).toBe('Zuspielung · Visador Radio – Funkhaus Nord')
  })

  it('nennt einen unbekannten Sender mit Ursache und Weg zurück', async () => {
    login('operator')
    const { wrapper } = await open('/stations/gibtsnicht')
    expect(wrapper.get('h1').text()).toBe('Sender nicht geladen')
    expect(wrapper.text()).toContain('Diesen Sender gibt es nicht.')
    expect(wrapper.get('a[href="/stations"]').text()).toBe('Zur Senderliste')
  })
})

describe('alte Adressen der Senderseite', () => {
  it.each([
    ['live', '/stations/visador'],
    ['domains', '/stations/visador/addresses'],
    ['migration', '/stations/visador/addresses'],
    ['relays', '/stations/visador/streams'],
  ])('leitet %s weiter', (tab, target) => {
    expect(legacyStationTabPath('visador', tab)).toBe(target)
  })

  it('lässt heutige Reiter in Ruhe', () => {
    expect(legacyStationTabPath('visador', 'streams')).toBeNull()
    expect(legacyStationTabPath('visador', 'general')).toBeNull()
  })

  it('leitet im Router um und behält den Pfad beim Reiterwechsel', async () => {
    login('operator')
    respond()
    const { router } = await import('../src/router')
    await router.push('/stations/visador/domains')
    expect(router.currentRoute.value.fullPath).toBe('/stations/visador/addresses')

    pageCrumbs.value = [{ label: 'Sender', to: '/stations' }, { label: 'Visador Radio' }]
    await router.push('/stations/visador/team')
    expect(pageCrumbs.value).toEqual([{ label: 'Sender', to: '/stations' }, { label: 'Visador Radio' }])

    await router.push('/stations')
    expect(pageCrumbs.value).toBeNull()
    vi.unstubAllGlobals()
  })

  // Seiten wie Sendemeldung und Mitschnitt schreiben Zeitraum oder Tag in die Adresse; ihr Fenstertitel bleibt dabei stehen.
  it('behält den Fenstertitel, wenn sich nur die Abfrage ändert', async () => {
    login('operator')
    respond()
    const { router } = await import('../src/router')
    await router.push('/stations/visador/recording')
    document.title = 'Mitschnitt · Visador Radio'
    await router.replace({ query: { day: '2026-12-24' } })
    expect(document.title).toBe('Mitschnitt · Visador Radio')
    await router.push('/stations')
    expect(document.title).not.toContain('Mitschnitt')
    vi.unstubAllGlobals()
  })
})
