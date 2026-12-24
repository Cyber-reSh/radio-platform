import { describe, expect, it } from 'vitest'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { ACTIONS, SUBJECTS, actionLabel, details, subjectLabel } from '../src/lib/audit'
import type { AuditEntry } from '../src/types'

function phpFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    return statSync(path).isDirectory() ? phpFiles(path) : path.endsWith('.php') ? [path] : []
  })
}

function entry(partial: Partial<AuditEntry>): AuditEntry {
  return { id: '1', actor: null, action: 'x', subject_type: null, subject_id: null, data: {}, created_at: '2026-12-21T10:00:00Z', ...partial }
}

describe('Protokoll', () => {
  it('kennt jeden Vorgang, den das Backend festhält', () => {
    const recorded = new Set<string>()
    for (const file of phpFiles(join(__dirname, '../../src'))) {
      for (const match of readFileSync(file, 'utf-8').matchAll(/->record\(\s*[^,]+,\s*'([a-z_]+\.[a-z_]+)'/g)) recorded.add(match[1])
    }
    expect(recorded.size).toBeGreaterThan(30)
    const missing = [...recorded].filter((action) => !(action in ACTIONS))
    expect(missing, `Bezeichnung fehlt in src/lib/audit.ts für: ${missing.join(', ')}`).toEqual([])
  })

  // Issue 201: Im Protokoll stand die Art des Eintrags als technisches Wort, etwa „station“.
  it('nennt jede Art von Eintrag auf Deutsch', () => {
    const types = new Set<string>()
    for (const file of phpFiles(join(__dirname, '../../src'))) {
      for (const match of readFileSync(file, 'utf-8').matchAll(/->record\(\s*[^,]+,\s*'[a-z_.]+',\s*(?:[^,']*\?\s*)?'([a-z_]+)'(?:\s*:\s*'([a-z_]+)')?/g)) {
        for (const type of [match[1], match[2]]) if (type) types.add(type)
      }
    }
    expect([...types]).toEqual(expect.arrayContaining(['station', 'platform', 'user', 'setting']))
    const missing = [...types].filter((type) => !(type in SUBJECTS))
    expect(missing, `Bezeichnung fehlt in src/lib/audit.ts für: ${missing.join(', ')}`).toEqual([])
    expect(subjectLabel(entry({ subject_type: 'station' }))).toBe('Sender')
    expect(subjectLabel(entry({ subject_type: 'neu' }))).toBe('neu')
    expect(subjectLabel(entry({ subject_type: null }))).toBe('')
  })

  it('zeigt unbekannte Vorgänge mit ihrem Kürzel', () => {
    expect(actionLabel('station.host_added')).toBe('Eigene Domain hinzugefügt')
    expect(actionLabel('neu.vorgang')).toBe('neu.vorgang')
  })

  it('nennt Domain, E-Mail und Namen statt Kennungen', () => {
    expect(details(entry({ subject_type: 'station', subject_id: 'visador', data: { host: 'radio.example', dns_ok: true } }))).toBe('visador · radio.example')
    expect(details(entry({ subject_type: 'user', subject_id: '01a29b2c-1111-7222-8333-444455556666', data: { role: 'station_admin', station: 'visador' } }))).toBe('Rolle station_admin')
    expect(details(entry({ subject_type: 'station', subject_id: 'visador', data: { user: 'team@example.org', role: 'station_team' } }))).toBe('visador · team@example.org · Rolle station_team')
    expect(details(entry({ subject_type: 'show', subject_id: '01a29b2c-1111-7222-8333-444455556666', data: { name: 'Morgenshow' } }))).toBe('Morgenshow')
    expect(details(entry({ subject_type: 'station', subject_id: 'visador', data: { recipients: 2 } }))).toBe('visador · 2 Empfänger')
  })
})
