/** Nur Pfade innerhalb der Anwendung als Ziel nach der Anmeldung, nie fremde Adressen. */
export function safeRedirect(value: unknown): string {
  if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//') || value.startsWith('/\\')) return '/'

  return value
}
