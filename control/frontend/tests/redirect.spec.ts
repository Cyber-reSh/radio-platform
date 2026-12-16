import { describe, expect, it } from 'vitest'
import { safeRedirect } from '../src/lib/redirect'

describe('safeRedirect', () => {
  it('lässt Pfade der Anwendung durch', () => {
    expect(safeRedirect('/stations/visador/streams')).toBe('/stations/visador/streams')
  })
  it.each(['https://example.org', '//example.org', '/\\example.org', 'stations', undefined, ['/a']])('lehnt %s ab', (value) => {
    expect(safeRedirect(value)).toBe('/')
  })
})
