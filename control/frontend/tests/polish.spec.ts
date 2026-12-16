import { afterEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import CopyField from '../src/components/CopyField.vue'
import SettingsView from '../src/views/SettingsView.vue'
import { durationHint } from '../src/lib/duration'
import { SETTING_GROUPS } from '../src/lib/settingGroups'

enableAutoUnmount(afterEach)

describe('Zeiträume lesbar', () => {
  it('rechnet in die nächstgrößere passende Einheit um', () => {
    expect(durationHint(900, 'Sekunden')).toBe('15 Minuten')
    expect(durationHint(60, 'Sekunden')).toBe('1 Minute')
    expect(durationHint(90, 'Sekunden')).toBe('etwa 1,5 Minuten')
    expect(durationHint(86400, 'Sekunden')).toBe('1 Tag')
    expect(durationHint(7200, 'Sekunden')).toBe('2 Stunden')
    expect(durationHint(168, 'Stunden')).toBe('7 Tage')
    expect(durationHint(90, 'Minuten')).toBe('etwa 1,5 Stunden')
  })

  it('schweigt, wenn der Wert schon gut lesbar ist oder keine Zeit ist', () => {
    expect(durationHint(30, 'Sekunden')).toBeNull()
    expect(durationHint(15, 'Minuten')).toBeNull()
    expect(durationHint(50, 'MB')).toBeNull()
    expect(durationHint('900', 'Sekunden')).toBeNull()
    expect(durationHint(0, 'Sekunden')).toBeNull()
  })

  it('zeigt die Umrechnung am Feld und folgt der Eingabe', async () => {
    const setting = { key: 'alerts.repeat_interval_seconds', label: 'Abstand zwischen Alarmen', type: 'int', value: 900, default: 900, is_default: true, min: 60, max: 86400, unit: 'Sekunden', description: 'Höchstens ein Alarm je Zeitraum.', allowed: null, item_hint: null }
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ settings: [setting] }), { status: 200, headers: { 'Content-Type': 'application/json' } })))
    const wrapper = mount(SettingsView)
    await flushPromises()
    expect(wrapper.get('[data-testid="duration-hint"]').text()).toBe('Das sind 15 Minuten.')
    expect(wrapper.text()).toContain('Vorgabe: 900 Sekunden (15 Minuten)')
    await wrapper.get('#setting-alerts\\.repeat_interval_seconds').setValue(7200)
    expect(wrapper.get('[data-testid="duration-hint"]').text()).toBe('Das sind 2 Stunden.')
    await wrapper.get('#setting-alerts\\.repeat_interval_seconds').setValue(45)
    expect(wrapper.find('[data-testid="duration-hint"]').exists()).toBe(false)
    // genau ein Feld je Einstellung, mit und ohne Umrechnung
    expect(wrapper.get('form.rp-setting').findAll('input, textarea, select')).toHaveLength(1)
    vi.unstubAllGlobals()
  })
})

describe('Quellpasswort', () => {
  it('bleibt verdeckt, bis jemand es anzeigen lässt; Kopieren nimmt den echten Wert', async () => {
    const writeText = vi.fn(async () => {})
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const wrapper = mount(CopyField, { props: { value: 'beispielwert', label: 'Passwort', secret: true } })
    expect(wrapper.text()).not.toContain('beispielwert')
    expect(wrapper.find('[data-testid="copy-masked"]').exists()).toBe(true)

    const [reveal, copy] = wrapper.findAll('button')
    expect(reveal!.attributes('aria-pressed')).toBe('false')
    await reveal!.trigger('click')
    expect(wrapper.text()).toContain('beispielwert')
    expect(reveal!.attributes('aria-pressed')).toBe('true')

    await reveal!.trigger('click')
    await copy!.trigger('click')
    expect(writeText).toHaveBeenCalledWith('beispielwert')
    expect(wrapper.text()).not.toContain('beispielwert')
    vi.unstubAllGlobals()
  })

  it('zeigt Werte ohne secret wie bisher', () => {
    const wrapper = mount(CopyField, { props: { value: 'ingest.example.org', label: 'Server' } })
    expect(wrapper.text()).toContain('ingest.example.org')
    expect(wrapper.findAll('button')).toHaveLength(1)
  })
})

describe('Wächter: Einstellungsgruppen', () => {
  it('jede Gruppe aus den Definitionen des Backends hat eine deutsche Überschrift (#13)', () => {
    const source = readFileSync(join(__dirname, '../../src/Settings/Application/Definitions.php'), 'utf8')
    const groups = [...new Set([...source.matchAll(/new SettingDefinition\('([a-z_]+)\./g)].map((m) => m[1]!))]
    expect(groups.length).toBeGreaterThan(5)
    expect(groups.filter((g) => !SETTING_GROUPS[g])).toEqual([])
  })
})
