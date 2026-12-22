// Tests für die beiden Hilfen des Browser-Prüfers: Er liest die Richtlinie aus der Compose-Datei der Auslieferung und
// passt sie an einen Prüfstand ohne TLS an. Aufruf: node --test tests/e2e/csp-check.test.mjs
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { policyForBase, shippedPolicy } from './csp-check.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')

test('liest die Vorgabe der Richtlinie aus der Compose-Datei der Auslieferung', () => {
  const policy = shippedPolicy(readFileSync(join(ROOT, 'deploy', 'origin', 'compose.yaml'), 'utf8'))
  assert.match(policy, /^default-src 'self';/)
  assert.match(policy, /script-src 'self';/)
  assert.match(policy, /frame-ancestors 'none'/)
  assert.doesNotMatch(policy, /[{}"]/)
})

test('liest auch eine andere Vorgabe und meldet eine fehlende verständlich', () => {
  assert.equal(shippedPolicy('      TRAEFIK_CSP: "${TRAEFIK_CSP:-default-src \'none\'; img-src https:}"\n'), "default-src 'none'; img-src https:")
  assert.throws(() => shippedPolicy('services:\n  traefik:\n    image: traefik\n'), /keine Vorgabe für TRAEFIK_CSP/)
})

test('ergänzt http: nur dort, wo die Richtlinie https: als Quelle erlaubt, und nur für einen Prüfstand ohne TLS', () => {
  const policy = "default-src 'self'; img-src 'self' data: https:; connect-src 'self' https:; form-action https://pay.example"
  assert.equal(policyForBase(policy, 'http://172.18.0.5:8080'), "default-src 'self'; img-src 'self' data: https: http:; connect-src 'self' https: http:; form-action https://pay.example")
  assert.equal(policyForBase(policy, 'https://app.example.org'), policy)
  assert.equal(policyForBase("default-src 'none'", 'http://172.18.0.5:8080'), "default-src 'none'")
})
