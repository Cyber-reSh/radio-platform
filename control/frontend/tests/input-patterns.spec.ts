import { describe, expect, it } from 'vitest'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'

function vueFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    return statSync(path).isDirectory() ? vueFiles(path) : path.endsWith('.vue') ? [path] : []
  })
}

// Issue 201: Browser lesen `pattern` mit dem Schalter v. Ein Muster, das darin ungültig ist, prüfen sie gar nicht.
describe('Muster in Eingabefeldern', () => {
  it('sind für Browser gültig', () => {
    const found: string[] = []
    const broken: string[] = []
    for (const file of vueFiles(join(__dirname, '../src'))) {
      for (const [, pattern] of readFileSync(file, 'utf-8').matchAll(/\spattern="([^"]+)"/g)) {
        found.push(pattern!)
        try {
          new RegExp(pattern!, 'v')
        } catch {
          broken.push(`${file}: ${pattern}`)
        }
      }
    }
    expect(found.length).toBeGreaterThan(0)
    expect(broken).toEqual([])
  })
})
