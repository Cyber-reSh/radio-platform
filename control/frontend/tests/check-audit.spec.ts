import { describe, expect, it } from 'vitest'
// @ts-expect-error Skript ohne Typen
import { evaluate } from '../scripts/check-audit.mjs'

const counts = (high: number, low = 0) => ({ metadata: { vulnerabilities: { info: 0, low, moderate: 0, high, critical: 0, total: high + low } }, vulnerabilities: high ? { vite: {} } : {} })

describe('Auswertung von npm audit', () => {
  it('lässt einen Lauf ohne Funde durch', () => {
    expect(evaluate(counts(0))).toEqual({ ok: true, message: 'npm audit: keine Sicherheitshinweise ab Stufe high in den ausgelieferten Paketen.' })
  })

  it('blockiert Funde ab der Schwelle und nennt die Pakete', () => {
    const result = evaluate(counts(2))
    expect(result.ok).toBe(false)
    expect(result.message).toContain('2 Sicherheitshinweis(e) ab Stufe high')
    expect(result.message).toContain('vite')
  })

  it('lässt Funde unter der Schwelle durch, mit anderer Schwelle blockieren sie', () => {
    expect(evaluate(counts(0, 3)).ok).toBe(true)
    expect(evaluate(counts(0, 3), 'low').ok).toBe(false)
    expect(evaluate(counts(0), 'unsinn').ok).toBe(false)
  })

  it('warnt nur, wenn das Verzeichnis nicht antwortet', () => {
    for (const report of [{ message: 'request to https://registry.npmjs.org/-/npm/v1/security/advisories/bulk failed' }, { error: { code: 'E503', summary: 'Service Unavailable' } }]) {
      const result = evaluate(report)
      expect(result.ok).toBe(true)
      expect(result.warning).toContain('fiel für diesen Lauf aus')
    }
  })

  it('blockiert ein fehlendes Lockfile und unbrauchbare Ausgaben', () => {
    expect(evaluate({ error: { code: 'ENOLOCK' } }).ok).toBe(false)
    expect(evaluate(null).ok).toBe(false)
    expect(evaluate({}).ok).toBe(false)
  })
})
