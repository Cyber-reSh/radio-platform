import { describe, expect, it } from 'vitest'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'

/** Die Oberfläche läuft unter „script-src 'self'“ (Issue 63): keine Inline-Skripte, keine Ereignis-Attribute, kein eval. */
function sources(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return name === 'player' ? [] : sources(path)
    return /\.(vue|ts)$/.test(name) ? [path] : []
  })
}

describe('Wächter: Content-Security-Policy', () => {
  it('lädt in index.html jedes Skript aus einer Datei', () => {
    const html = readFileSync(join(__dirname, '../index.html'), 'utf-8')
    const scripts = [...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/g)]
    expect(scripts.length).toBeGreaterThan(0)
    for (const [, attributes, body] of scripts) {
      expect(attributes, 'Skript ohne src').toMatch(/\bsrc=/)
      expect(body.trim(), 'Inline-Skript').toBe('')
    }
    expect(html).not.toMatch(/\son[a-z]+\s*=/i)
    expect(html).not.toMatch(/<style\b/i)
  })

  it('nutzt im Code der Oberfläche weder eval noch new Function', () => {
    const offenders = sources(join(__dirname, '../src')).filter((file) => /\beval\(|new Function\(/.test(readFileSync(file, 'utf-8')))
    expect(offenders).toEqual([])
  })
})
