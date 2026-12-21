/**
 * Token aus einem Link per Mail oder Freigabe. Es steht im Fragment der Adresse (`/invite#…`), das der Browser nie an
 * einen Server schickt, und geht als Kopfzeile an die API. So landet es in keinem Zugriffsprotokoll.
 */
export const LINK_TOKEN_HEADER = 'X-Link-Token'

export function linkToken(route: { hash: string }): string | null {
  const token = route.hash.replace(/^#/, '')
  return /^[a-f0-9]{64}$/.test(token) ? token : null
}

export function linkTokenHeaders(token: string): Record<string, string> {
  return { [LINK_TOKEN_HEADER]: token }
}

export const INCOMPLETE_LINK = 'Dieser Link ist unvollständig. Prüf, ob er ganz kopiert ist, oder lass dir einen neuen schicken.'
