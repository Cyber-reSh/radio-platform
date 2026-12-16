import { afterEach, describe, expect, it, vi } from 'vitest'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import RelaysTab from '../src/views/station/RelaysTab.vue'
import SettingsView from '../src/views/SettingsView.vue'
import { describedBy } from '../src/lib/fieldError'
import type { StationDetail } from '../src/types'

enableAutoUnmount(afterEach)

const station = { slug: 'visador', name: 'Visador Radio' } as unknown as StationDetail

function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

describe('Feldfehler', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('verweist nur bei einem Fehler auf die Meldung und behält Hinweise', () => {
    expect(describedBy(undefined, 'relay-host')).toBeUndefined()
    expect(describedBy('', 'alias-path', 'alias-path-hint')).toBe('alias-path-hint')
    expect(describedBy('Pfad fehlt.', 'alias-path', 'alias-path-hint')).toBe('alias-path-error alias-path-hint')
  })

  it('zeigt die Meldung des Servers am Feld und verknüpft sie für Screenreader', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        return json({ error: { code: 'invalid', message: 'Prüfe die markierten Felder.', fields: { host: 'Gib den Server des Partners an, etwa stream.example.org.', port: 'Der Port liegt zwischen 1 und 65535.' } } }, 422)
      }
      return json(String(url).endsWith('/relays') ? { relays: [] } : { streams: [{ template: 'mp3', name: 'MP3 128' }] })
    }))
    const wrapper = mount(RelaysTab, { props: { station, manage: true } })
    await flushPromises()
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const host = wrapper.get('#relay-host')
    expect(host.attributes('aria-invalid')).toBe('true')
    expect(host.attributes('aria-describedby')).toBe('relay-host-error')
    expect(wrapper.get('#relay-host-error').text()).toBe('Gib den Server des Partners an, etwa stream.example.org.')
    expect(wrapper.get('#relay-port-error').text()).toBe('Der Port liegt zwischen 1 und 65535.')
    expect(wrapper.get('#relay-password').attributes('aria-describedby')).toBeUndefined()
    expect(wrapper.findAll('[data-testid="field-error"]')).toHaveLength(2)
  })

  it('meldet Fehler einer Einstellung sofort und verknüpft Fehler und Beschreibung', async () => {
    const setting = { key: 'live.stale_after_seconds', group: 'live', label: 'Live-Daten veraltet nach', type: 'int', value: 30, default: 30, is_default: true, min: 5, max: 3600, unit: 'Sekunden', description: 'Ist der letzte Stand älter, gilt er als veraltet.', allowed: null, item_hint: null }
    vi.stubGlobal('fetch', vi.fn(async (_url: string, init?: RequestInit) =>
      init?.method === 'PATCH'
        ? json({ error: { code: 'invalid', message: 'Live-Daten veraltet nach muss zwischen 5 und 3600 Sekunden liegen.' } }, 422)
        : json({ settings: [setting] }),
    ))
    const wrapper = mount(SettingsView)
    await flushPromises()
    await wrapper.get('#setting-live\\.stale_after_seconds').setValue(2)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const error = wrapper.get('[data-testid="field-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain('zwischen 5 und 3600 Sekunden')
    expect(wrapper.get('#setting-live\\.stale_after_seconds').attributes('aria-describedby')).toBe('setting-live.stale_after_seconds-error setting-live.stale_after_seconds-hint')
  })
})

describe('Wächter: Felder mit Fehlerzustand', () => {
  function vueFiles(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
      const path = join(dir, name)
      return statSync(path).isDirectory() ? vueFiles(path) : path.endsWith('.vue') ? [path] : []
    })
  }

  it('jedes Feld mit aria-invalid verweist mit describedBy auf seine Meldung', () => {
    const missing: string[] = []
    for (const file of vueFiles(join(__dirname, '../src'))) {
      readFileSync(file, 'utf8').split('\n').forEach((line, index) => {
        if (line.includes(':aria-invalid=') && !line.includes(':aria-describedby="describedBy(')) missing.push(`${file.replace(/.*src[\\/]/, 'src/')}:${index + 1}`)
      })
    }
    expect(missing).toEqual([])
  })
})
