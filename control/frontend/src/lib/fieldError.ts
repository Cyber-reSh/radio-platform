/**
 * Wert für `aria-describedby`: die Fehlermeldung des Feldes (falls es eine gibt) und weitere Hinweise.
 * Screenreader lesen so beim Fokus auf dem Feld, was daran nicht stimmt.
 */
export function describedBy(message: string | null | undefined, id: string, ...hints: string[]): string | undefined {
  const ids = [...(message ? [`${id}-error`] : []), ...hints]

  return ids.length ? ids.join(' ') : undefined
}
