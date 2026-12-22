import { describe, expect, it } from 'vitest'
import { dnsLabel, dnsState, nextHostMessage } from '../src/lib/hosts'
import type { CustomHost } from '../src/types'

function host(over: Partial<CustomHost>): CustomHost {
  return { id: '1', host: 'listen.sender.de', dns_ok: true, dns_message: 'DNS ok', dns_checked_at: null, tls_method: 'http', tls_ok: true, tls_message: 'TLS ok', ownership_ok: true, ownership_message: null, ready: true, records: [], ...over }
}

describe('Eigene Domain: Besitznachweis (#68)', () => {
  it('nennt zuerst den fehlenden Besitznachweis', () => {
    const waiting = host({ ownership_ok: false, ownership_message: 'Als Nachweis fehlt der TXT-Eintrag _radio-verify.listen.sender.de.', ready: false })
    expect(dnsLabel(waiting)).toBe('Wartet auf den Besitznachweis (TXT-Eintrag)')
    expect(dnsState(waiting)).toBe('warn')
    expect(nextHostMessage(waiting)).toBe('Als Nachweis fehlt der TXT-Eintrag _radio-verify.listen.sender.de.')
  })

  it('zeigt danach DNS und Zertifikat wie bisher', () => {
    expect(dnsLabel(host({}))).toBe('DNS zeigt auf die Plattform')
    expect(nextHostMessage(host({ dns_ok: false, dns_message: 'Kein Eintrag', ready: false }))).toBe('Kein Eintrag')
    expect(nextHostMessage(host({ tls_ok: false, tls_message: 'Zertifikat fehlt', ready: false }))).toBe('Zertifikat fehlt')
    // Antworten einer älteren Steuerung ohne das Feld gelten wie bisher.
    expect(dnsLabel(host({ ownership_ok: undefined, dns_ok: false, ready: false }))).toBe('Wartet auf DNS')
  })
})
