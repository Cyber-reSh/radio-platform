import { reactive } from 'vue'

export interface ConfirmRequest {
  title: string
  /** Absätze mit den Folgen, am besten mit Zahlen. */
  lines: string[]
  /** Optionale Aufzählung, etwa die betroffenen Sender. */
  items?: string[]
  confirmLabel: string
  /** `danger` für Entfernen und Abschalten, sonst der gelbe Hauptknopf. */
  tone?: 'default' | 'danger'
}

interface ConfirmState {
  request: ConfirmRequest | null
  resolve: ((ok: boolean) => void) | null
}

/** Eine Rückfrage zur Zeit; der Dialog in App.vue zeigt sie an. */
export const confirmState = reactive<ConfirmState>({ request: null, resolve: null })

/** Fragt nach, bevor etwas mit spürbaren Folgen passiert. Eine neue Frage beantwortet eine offene mit „Abbrechen“. */
export function confirmAction(request: ConfirmRequest): Promise<boolean> {
  answerConfirm(false)

  return new Promise((resolve) => {
    confirmState.request = request
    confirmState.resolve = resolve
  })
}

export function answerConfirm(ok: boolean): void {
  const resolve = confirmState.resolve
  confirmState.request = null
  confirmState.resolve = null
  resolve?.(ok)
}

/** „Gerade sind 42 Hörer verbunden.“ – mit null, wenn die Live-Daten fehlen. */
export function listenersSentence(count: number | null, unknown = 0): string {
  if (count === null) return 'Wie viele Hörer gerade verbunden sind, ist nicht bekannt: Es liegen noch keine Live-Daten vor.'
  const known = count === 0 ? 'Gerade ist kein Hörer verbunden.' : count === 1 ? 'Gerade ist 1 Hörer verbunden.' : `Gerade sind ${count} Hörer verbunden.`
  if (unknown === 0) return known

  return `${known} Bei ${unknown === 1 ? 'einem Sender' : `${unknown} Sendern`} fehlen die Live-Daten, dort können weitere dazukommen.`
}

/** Folge eines Encoder-Neustarts für die Hörer, nur wenn jemand betroffen ist. */
export function reconnectSentence(count: number | null): string | null {
  if (count === 0) return null
  const who = count === null ? 'Verbundene Hörer verlieren' : count === 1 ? 'Er verliert' : 'Sie verlieren'

  return `${who} dabei kurz den Stream; die meisten Player verbinden sich von selbst neu.`
}
