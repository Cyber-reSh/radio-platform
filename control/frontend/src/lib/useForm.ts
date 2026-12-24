import { ref } from 'vue'
import { ApiError, errorMessage } from '@/api'

/** Zustand eines Formulars: läuft, Fehlermeldung mit Kennung, Meldungen je Feld. */
export function useForm() {
  const busy = ref(false)
  const error = ref<string | null>(null)
  const code = ref<string | null>(null)
  const fields = ref<Record<string, string>>({})

  async function run<T>(action: () => Promise<T>): Promise<T | undefined> {
    busy.value = true
    error.value = null
    code.value = null
    fields.value = {}
    try {
      return await action()
    } catch (e) {
      error.value = errorMessage(e)
      if (e instanceof ApiError) {
        code.value = e.code
        fields.value = e.fields
      }
      return undefined
    } finally {
      busy.value = false
    }
  }

  return { busy, error, code, fields, run }
}
