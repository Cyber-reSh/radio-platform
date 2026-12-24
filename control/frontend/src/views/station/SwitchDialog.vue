<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { useReturnFocus } from '@/lib/formFocus'
import { describedBy } from '@/lib/fieldError'
import { describeSuggestion, localInputIn, localInputToIso, type PlanMode, type SoundChange, type Suggestion } from '@/lib/sound'
import { listenersSentence, reconnectSentence } from '@/lib/confirm'

const props = defineProps<{ slug: string; stationName: string; target: boolean; restarts: boolean; listeners: number | null }>()
const emit = defineEmits<{ done: [change: SoundChange]; close: [] }>()

const dialog = ref<HTMLDialogElement | null>(null)
const mode = ref<PlanMode>('now')
const runAt = ref(localInputIn(60))
const windowEnd = ref(localInputIn(6 * 60))
const onDeadline = ref<'run' | 'cancel'>('run')
const earlyWhenEmpty = ref(true)
const suggestion = ref<Suggestion | null>(null)
const suggestionText = ref('')
const { busy, error, fields, run } = useForm()
useReturnFocus()

const title = computed(() => (props.target ? 'Bearbeitung einschalten' : 'Bearbeitung ausschalten'))
const consequence = computed(() => {
  const lines = [props.target
    ? 'Die Hörer hören den Sender danach mit der Bearbeitung, die auf Sendung eingestellt ist.'
    : 'Die Hörer hören den Sender danach so, wie die Zuspielung ihn liefert.']
  if (props.restarts) {
    const reconnect = reconnectSentence(props.listeners)
    lines.push(`Der Encoder von ${props.stationName} startet dafür neu, weil Streams oder fremde Server die Zuspielung sonst unverändert weitergeben.`)
    if (reconnect) lines.push(`${listenersSentence(props.listeners)} ${reconnect}`)
  } else {
    lines.push(`Die Umstellung blendet weich über; niemand verliert die Verbindung. ${listenersSentence(props.listeners)}`)
  }
  return lines
})

onMounted(async () => {
  await nextTick()
  if (dialog.value && typeof dialog.value.showModal === 'function') dialog.value.showModal()
  else dialog.value?.setAttribute('open', '')
})

// Für „zur ruhigsten Zeit“ holt der Dialog den Vorschlag, sobald Art oder Fenster wechseln.
watch([mode, windowEnd], async () => {
  if (mode.value !== 'quietest') return
  suggestion.value = null
  suggestionText.value = 'Suche die ruhigste Zeit …'
  const to = localInputToIso(windowEnd.value)
  if (!to) {
    suggestionText.value = 'Wähle das Ende des Zeitfensters.'
    return
  }
  try {
    const result = await api<{ suggestion: Suggestion | null }>('GET', `/api/stations/${props.slug}/sound/plan/suggestion?to=${encodeURIComponent(to)}`)
    suggestion.value = result.suggestion
    suggestionText.value = result.suggestion
      ? describeSuggestion(result.suggestion)
      : 'Für diesen Sender gibt es noch keinen Hörerverlauf. Wähle „sobald niemand zuhört“ oder eine feste Uhrzeit.'
  } catch (e) {
    suggestionText.value = `Kein Vorschlag: ${errorMessage(e)}`
  }
}, { immediate: true })

async function submit(): Promise<void> {
  const body: Record<string, unknown> = { enabled: props.target, mode: mode.value }
  if (mode.value === 'at') body.run_at = localInputToIso(runAt.value)
  if (mode.value === 'quietest' || mode.value === 'no_listeners') body.window_end = localInputToIso(windowEnd.value)
  if (mode.value === 'quietest') body.early_when_empty = earlyWhenEmpty.value
  if (mode.value === 'no_listeners') body.on_deadline = onDeadline.value
  const result = await run(() => api<SoundChange>('POST', `/api/stations/${props.slug}/sound/switch`, body))
  if (result !== undefined) emit('done', result)
}

function onCancel(event: Event): void {
  event.preventDefault()
  emit('close')
}
</script>

<template>
  <dialog ref="dialog" class="rp-dialog" aria-labelledby="switch-title" data-testid="switch-dialog" @cancel="onCancel">
    <form class="bc-panel" @submit.prevent="submit">
      <div class="bc-panel__head"><h2 id="switch-title" class="bc-panel__title">{{ title }}</h2></div>
      <div class="bc-panel__body rp-dialog__body">
        <p v-for="(line, index) in consequence" :key="index">{{ line }}</p>
        <ErrorAlert title="Nicht umgestellt" :message="error" />
        <fieldset class="rp-choice">
          <legend class="rp-label">Wann?</legend>
          <label><input v-model="mode" type="radio" value="now" data-testid="mode-now" /> Sofort</label>
          <label><input v-model="mode" type="radio" value="at" data-testid="mode-at" /> Zu einer Uhrzeit</label>
          <div v-if="mode === 'at'" class="rp-choice__detail">
            <label for="switch-run-at" class="bc-sr">Uhrzeit</label>
            <input id="switch-run-at" v-model="runAt" class="bc-input" type="datetime-local" required :aria-invalid="!!fields.run_at" :aria-describedby="describedBy(fields.run_at, 'switch-run-at')" />
            <FieldError for-id="switch-run-at" :message="fields.run_at" />
          </div>
          <label><input v-model="mode" type="radio" value="quietest" data-testid="mode-quietest" /> Zur ruhigsten Zeit</label>
          <label><input v-model="mode" type="radio" value="no_listeners" data-testid="mode-no-listeners" /> Sobald niemand zuhört</label>
          <div v-if="mode === 'quietest' || mode === 'no_listeners'" class="rp-choice__detail">
            <label for="switch-window-end" class="rp-label">{{ mode === 'quietest' ? 'Spätestens bis' : 'Längstens warten bis' }}</label>
            <input id="switch-window-end" v-model="windowEnd" class="bc-input" type="datetime-local" required :aria-invalid="!!fields.window_end" :aria-describedby="describedBy(fields.window_end, 'switch-window-end')" />
            <FieldError for-id="switch-window-end" :message="fields.window_end" />
            <template v-if="mode === 'quietest'">
              <p class="rp-hint" role="status" data-testid="suggestion">{{ suggestionText }}</p>
              <label><input v-model="earlyWhenEmpty" type="checkbox" /> Früher umstellen, sobald niemand zuhört</label>
            </template>
            <template v-else>
              <p class="rp-hint">„Niemand hört zu“ zählt nur mit frischen Live-Daten. Fehlen sie, wartet die Umstellung.</p>
              <span class="rp-label">Hört bis dahin immer jemand zu:</span>
              <label><input v-model="onDeadline" type="radio" value="run" /> trotzdem umstellen</label>
              <label><input v-model="onDeadline" type="radio" value="cancel" /> Umstellung verwerfen</label>
            </template>
          </div>
        </fieldset>
      </div>
      <div class="bc-panel__foot">
        <button class="bc-button bc-button--secondary" type="button" @click="emit('close')">Abbrechen</button>
        <button
          class="bc-button"
          type="submit"
          :disabled="busy || (mode === 'quietest' && suggestion === null)"
          data-testid="switch-submit"
        >{{ mode === 'now' ? title : 'Umstellung planen' }}</button>
      </div>
    </form>
  </dialog>
</template>
