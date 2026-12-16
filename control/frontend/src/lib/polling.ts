/** Abstand für den nächsten Versuch, solange die Steuerung ihren eingestellten Abstand noch nicht gemeldet hat. */
export const RETRY_SECONDS = 10

/**
 * Ruft `load` wiederholt auf; `load` gibt den Abstand bis zum nächsten Abruf in Sekunden zurück und fängt eigene Fehler selbst ab.
 * `stop()` wirkt auch auf einen Abruf, der gerade läuft: Danach plant sich nichts mehr ein.
 */
export function startPolling(load: () => Promise<number>): () => void {
  let stopped = false
  let timer: ReturnType<typeof setTimeout> | undefined

  async function tick(): Promise<void> {
    const seconds = await load()
    if (!stopped) timer = setTimeout(() => void tick(), seconds * 1000)
  }

  void tick()

  return () => {
    stopped = true
    clearTimeout(timer)
  }
}
