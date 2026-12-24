import { nextTick, onMounted, onUnmounted, watch, type Ref } from 'vue'

type Target = HTMLElement | null

const FIELDS = 'input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)'

/** Das Element mit dem Fokus; ohne Fokus meldet der Browser `body`, das zählt hier als keines. */
function focused(): Target {
  const element = document.activeElement
  return element instanceof HTMLElement && element !== document.body ? element : null
}

export function focusFirstField(root: Target): void {
  root?.querySelector<HTMLElement>(FIELDS)?.focus()
}

/**
 * Für Formulare, die ein Knopf einblendet: Beim Öffnen steht der Fokus im ersten Feld, beim Schließen wieder auf dem
 * Knopf, der es geöffnet hat. Verschwindet dieser Knopf, solange das Formular offen ist, nimmt der Fokus `trigger`.
 * `open` liefert einen wahren Wert, solange das Formular offen ist; wechselt er, etwa zum nächsten Eintrag, steht der
 * Fokus wieder im ersten Feld.
 */
export function useFormFocus(open: () => unknown, form: Ref<Target>, trigger?: Ref<Target>): void {
  let opener: Target = null
  watch(open, async (now) => {
    if (now) {
      const element = focused()
      if (!form.value?.contains(element)) opener = element
      await nextTick()
      focusFirstField(form.value)
      return
    }
    await nextTick()
    const target = opener?.isConnected ? opener : trigger?.value
    opener = null
    target?.focus()
  })
  onMounted(() => {
    if (open()) focusFirstField(form.value)
  })
}

/** Für Dialoge, die mit `v-if` erscheinen: Verschwinden sie, bekommt das Element davor den Fokus zurück. */
export function useReturnFocus(): void {
  const opener = focused()
  onUnmounted(() => {
    if (opener?.isConnected) opener.focus()
  })
}
