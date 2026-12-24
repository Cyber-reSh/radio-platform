import { ApiError } from '@/api'
import type { CreationOptionsJson, RequestOptionsJson } from '@/types'

/** Antwort des Geräts, wie die API sie erwartet: alle Bytes als Base64url. */
export interface CredentialJson { id: string; rawId: string; type: string; response: Record<string, string | string[]> }

/** Browser geben Passkeys nur über TLS oder auf localhost heraus; sonst fehlt `navigator.credentials`. */
export function passkeysSupported(): boolean {
  return typeof window.PublicKeyCredential === 'function' && typeof navigator.credentials?.create === 'function'
}

function decode(text: string): ArrayBuffer {
  const binary = atob(text.replace(/-/g, '+').replace(/_/g, '/'))
  const bytes = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i)

  return bytes.buffer
}

function encode(buffer: ArrayBuffer): string {
  let binary = ''
  for (const byte of new Uint8Array(buffer)) binary += String.fromCharCode(byte)

  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function descriptors(list: { type: string; id: string }[] | undefined): PublicKeyCredentialDescriptor[] {
  return (list ?? []).map((item) => ({ ...item, type: 'public-key', id: decode(item.id) }))
}

/** Übersetzt die Fehler des Browsers; ihre eigenen Texte sind englisch und nennen keinen nächsten Schritt. */
function explain(error: unknown, step: 'create' | 'get', rpId: string | undefined): ApiError {
  const name = error instanceof Error || error instanceof DOMException ? error.name : ''
  const again = step === 'create' ? 'Versuch es noch einmal.' : 'Versuch es noch einmal oder melde dich mit deinem Passwort an.'
  const messages: Record<string, string> = {
    NotAllowedError: step === 'create'
      ? `Das Einrichten wurde abgebrochen oder hat zu lange gedauert. ${again}`
      : `Die Anmeldung wurde abgebrochen, oder auf diesem Gerät liegt kein passender Passkey. ${again}`,
    InvalidStateError: 'Auf diesem Gerät liegt schon ein Passkey für dein Konto. Du kannst dich damit anmelden.',
    NotSupportedError: 'Dieses Gerät kann keinen passenden Passkey anlegen. Nimm ein anderes Gerät, etwa dein Telefon.',
    ConstraintError: 'Dieses Gerät kann Fingerabdruck, Gesicht oder PIN nicht prüfen. Richte eine Bildschirmsperre ein oder nimm ein anderes Gerät.',
    SecurityError: `Passkeys gelten nur unter der eigenen Adresse der Plattform. Öffne ${rpId ? `https://${rpId}` : 'die Oberfläche unter ihrer eigenen Adresse'} und versuch es dort noch einmal.`,
  }

  return new ApiError(0, `passkey_${name || 'failed'}`, messages[name] ?? `Dein Gerät hat den Vorgang nicht abgeschlossen. ${again}`)
}

async function ask(step: 'create' | 'get', rpId: string | undefined, action: () => Promise<Credential | null>): Promise<PublicKeyCredential> {
  let credential: Credential | null
  try {
    credential = await action()
  } catch (error) {
    throw explain(error, step, rpId)
  }
  if (!credential) throw explain(null, step, rpId)

  return credential as PublicKeyCredential
}

/** Lässt das Gerät einen neuen Passkey anlegen. */
export async function createPasskey(options: CreationOptionsJson): Promise<CredentialJson> {
  const credential = await ask('create', options.rp.id, () => navigator.credentials.create({
    publicKey: {
      ...options,
      challenge: decode(options.challenge),
      user: { ...options.user, id: decode(options.user.id) },
      excludeCredentials: descriptors(options.excludeCredentials),
    },
  }))
  const response = credential.response as AuthenticatorAttestationResponse

  return {
    id: credential.id,
    rawId: encode(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: encode(response.clientDataJSON),
      attestationObject: encode(response.attestationObject),
      transports: typeof response.getTransports === 'function' ? response.getTransports() : [],
    },
  }
}

/** Lässt die Person einen Passkey auswählen und bestätigen. */
export async function requestPasskey(options: RequestOptionsJson): Promise<CredentialJson> {
  const credential = await ask('get', options.rpId, () => navigator.credentials.get({
    publicKey: { ...options, challenge: decode(options.challenge), allowCredentials: descriptors(options.allowCredentials) },
  }))
  const response = credential.response as AuthenticatorAssertionResponse

  return {
    id: credential.id,
    rawId: encode(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: encode(response.clientDataJSON),
      authenticatorData: encode(response.authenticatorData),
      signature: encode(response.signature),
      ...(response.userHandle ? { userHandle: encode(response.userHandle) } : {}),
    },
  }
}

const DEVICES: [RegExp, string][] = [
  [/iPhone/, 'iPhone'],
  [/iPad/, 'iPad'],
  [/Android/, 'Android-Gerät'],
  [/Windows/, 'Windows-Rechner'],
  [/Macintosh/, 'Mac'],
  [/CrOS/, 'Chromebook'],
  [/Linux/, 'Linux-Rechner'],
]

/** Vorschlag für den Namen eines neuen Passkeys; umbenennen geht jederzeit. */
export function deviceName(userAgent: string = navigator.userAgent): string {
  return DEVICES.find(([pattern]) => pattern.test(userAgent))?.[1] ?? 'Passkey'
}
