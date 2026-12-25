<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Download, Play } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { startPolling } from '@/lib/polling'
import {
  RECORDING_STATES, dayLabel, dayRows, excerptSpan, findTime, formatBytes, loadExcerpt, requestExcerpt, saveBlob, storageForecast, wallTime, wallTimeAfter,
  type RecordingDay, type RecordingFile, type RecordingOverview,
} from '@/lib/recording'
import { formatDuration } from '@/lib/stats'
import { useForm } from '@/lib/useForm'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const route = useRoute()
const router = useRouter()

/** So oft holt die Seite den Stand neu, solange sie offen ist: Der Mitschnitt meldet sich selbst in diesem Abstand. */
const REFRESH_SECONDS = 30
const DAY_MS = 86_400_000

const base = computed(() => `/api/stations/${props.station.slug}`)
const overview = ref<RecordingOverview | null>(null)
const loadError = ref<string | null>(null)
const settings = ref({ stream: '', days: '' as number | string })
const settingsForm = useForm()
const saved = ref<string | null>(null)

const day = ref(typeof route.query.day === 'string' ? route.query.day : '')
const files = ref<RecordingDay | null>(null)
const dayError = ref<string | null>(null)
let dayRequest = 0

const player = ref<HTMLAudioElement | null>(null)
const playing = ref<RecordingFile | null>(null)
const position = ref(0)
const jumpTime = ref('')
const jumpError = ref<string | null>(null)

const excerptFrom = ref('')
const excerptTo = ref('')
const excerptForm = useForm()
const excerptDone = ref<string | null>(null)
const progress = ref<{ loaded: number; total: number } | null>(null)
let download: AbortController | null = null

const state = computed(() => (overview.value ? RECORDING_STATES[overview.value.state.key] : null))
const chosenStream = computed(() => overview.value?.streams.find((s) => s.template === settings.value.stream) ?? overview.value?.streams[0] ?? null)
/** Ein leeres Feld heißt: Es gilt die Vorgabe der Plattform. */
const chosenDays = computed(() => (settings.value.days === '' ? null : Number(settings.value.days)))
const effectiveDays = computed(() => chosenDays.value ?? overview.value?.limits.default_days ?? 0)
const forecast = computed(() => (overview.value && chosenStream.value && effectiveDays.value > 0 ? storageForecast(overview.value, chosenStream.value.bytes_per_day, effectiveDays.value) : null))
const changed = computed(() => {
  const o = overview.value

  return !!o && (settings.value.stream !== (o.stream ?? '') || chosenDays.value !== (o.days_default ? null : o.days))
})
/** Tage mit Aufzeichnung, der jüngste zuerst. */
const recordedDays = computed(() => [...(overview.value?.recorded_days ?? [])].sort().reverse())
const rows = computed(() => (files.value ? dayRows(files.value) : []))
const clock = computed(() => (playing.value ? wallTimeAfter(playing.value.from, position.value) : ''))
const percent = computed(() => (progress.value && progress.value.total > 0 ? Math.floor((progress.value.loaded / progress.value.total) * 100) : 0))

/** Die meisten Stream-Formate tragen ihre Bitrate schon im Namen. */
function streamLabel(stream: { name: string; bitrate: number }): string {
  return stream.name.includes(String(stream.bitrate)) ? stream.name : `${stream.name}, ${stream.bitrate} kbit/s`
}

/** Übernimmt einen Stand vom Server. Was gerade im Formular steht, bleibt, solange es noch nicht gespeichert ist. */
function apply(data: RecordingOverview, reset: boolean): void {
  const untouched = !changed.value
  overview.value = data
  if (reset || untouched) settings.value = { stream: data.stream ?? '', days: data.days_default ? '' : data.days }
}

async function load(): Promise<number> {
  try {
    const first = overview.value === null
    const data = await api<RecordingOverview>('GET', `${base.value}/recording`)
    loadError.value = null
    apply(data, first)
    if (!day.value && data.recorded_days.length) day.value = recordedDays.value[0]!
  } catch (e) {
    loadError.value = errorMessage(e)
  }

  return REFRESH_SECONDS
}

async function loadDay(): Promise<void> {
  const request = ++dayRequest
  dayError.value = null
  if (!day.value) return
  try {
    const result = await api<RecordingDay>('GET', `${base.value}/recordings?day=${encodeURIComponent(day.value)}`)
    if (request === dayRequest) files.value = result
  } catch (e) {
    if (request !== dayRequest) return
    files.value = null
    dayError.value = errorMessage(e)
  }
}

async function patch(body: Record<string, unknown>, message: string): Promise<void> {
  saved.value = null
  const result = await settingsForm.run(() => api<RecordingOverview>('PATCH', `${base.value}/recording`, body))
  if (!result) return
  apply(result, 'days' in body)
  saved.value = message
}

async function toggle(enabled: boolean): Promise<void> {
  if (!enabled) {
    const ok = await confirmAction({
      title: 'Mitschnitt ausschalten?',
      lines: ['Ab jetzt wird nichts mehr aufgezeichnet. Bist du zur Aufzeichnung verpflichtet, entsteht eine Lücke.', 'Vorhandene Dateien bleiben, bis ihre Frist abgelaufen ist.'],
      confirmLabel: 'Mitschnitt ausschalten',
      tone: 'danger',
    })
    if (!ok) return
  }
  await patch({ enabled }, enabled ? 'Der Mitschnitt ist eingeschaltet. Die erste Datei erscheint hier, sobald der Stream läuft.' : 'Der Mitschnitt ist ausgeschaltet.')
}

async function saveSettings(): Promise<void> {
  const o = overview.value
  if (!o || !changed.value) return
  const lost = o.oldest_at !== null && effectiveDays.value < o.days && Date.parse(o.oldest_at) < Date.now() - effectiveDays.value * DAY_MS
  if (lost) {
    const ok = await confirmAction({
      title: `Nur noch ${effectiveDays.value} Tage aufbewahren?`,
      lines: [`Alles, was älter als ${effectiveDays.value} Tage ist, wird in den nächsten Minuten endgültig gelöscht. Der älteste Mitschnitt ist vom ${formatDateTime(o.oldest_at)}.`],
      confirmLabel: 'Frist verkürzen',
      tone: 'danger',
    })
    if (!ok) return
  }
  await patch({ stream: settings.value.stream || null, days: chosenDays.value }, 'Gespeichert.')
}

async function play(file: RecordingFile, seconds = 0): Promise<void> {
  jumpError.value = null
  const same = playing.value?.name === file.name
  playing.value = file
  position.value = seconds
  await nextTick()
  const audio = player.value
  if (!audio) return
  if (!same) audio.src = file.url
  // Vor den ersten Daten der Datei merkt sich der Browser die Stelle und beginnt dort.
  audio.currentTime = seconds
  audio.focus()
  // Lehnt der Browser das Abspielen ohne Klick ab, bleibt der Player mit seinem eigenen Knopf stehen.
  await audio.play()?.catch(() => undefined)
}

function jump(): void {
  const target = files.value && jumpTime.value ? findTime(files.value, jumpTime.value) : null
  if (!target) {
    jumpError.value = `Um ${jumpTime.value || 'diese Uhrzeit'} ist an diesem Tag nichts aufgezeichnet. In der Liste unten siehst du, welche Zeiten es gibt.`
    return
  }
  void play(target.file, target.seconds)
}

function onPlayerError(): void {
  if (!playing.value || !player.value?.getAttribute('src')) return
  jumpError.value = 'Der Browser kann diese Datei nicht abspielen. Vielleicht ist ihre Frist gerade abgelaufen: Lade die Seite neu. Sonst lade die Datei herunter und öffne sie in einem Abspielprogramm.'
}

async function fetchExcerpt(): Promise<void> {
  excerptDone.value = null
  download = new AbortController()
  const { signal } = download
  const result = await excerptForm.run(async () => {
    const excerpt = await requestExcerpt(props.station.slug, excerptSpan(day.value, excerptFrom.value, excerptTo.value))
    progress.value = { loaded: 0, total: excerpt.bytes }
    try {
      saveBlob(await loadExcerpt(excerpt, (loaded) => (progress.value = { loaded, total: excerpt.bytes }), signal), excerpt.filename)
    } catch (e) {
      if (signal.aborted) return null
      throw e
    }

    return excerpt
  })
  progress.value = null
  if (!result) return
  const missing = result.gaps.map((gap) => `${wallTime(gap.from)} bis ${wallTime(gap.to)}`)
  excerptDone.value = `${result.filename} ist gespeichert (${formatBytes(result.bytes)}).${missing.length ? ` Darin fehlt Ton: ${missing.join(', ')}.` : ''}`
}

// Der Tag steht in der Adresse, damit sich eine Stelle als Link weitergeben lässt.
watch(day, () => {
  files.value = null
  playing.value = null
  jumpError.value = null
  excerptDone.value = null
  if (route.query.day !== day.value) void router.replace({ query: { ...route.query, day: day.value || undefined } })
  void loadDay()
})

let stop: (() => void) | null = null
onMounted(() => {
  stop = startPolling(load)
  if (day.value) void loadDay()
})
onBeforeUnmount(() => {
  stop?.()
  download?.abort()
})
</script>

<template>
  <div class="bc-panel__body rp-recording">
    <h3 class="rp-subtitle">Mitschnitt des Programms</h3>
    <p class="rp-hint">Zeichnet auf, was die Hörer bekommen, und löscht es nach der eingestellten Frist. So kannst du eine Beanstandung prüfen oder ein Interview noch einmal holen.</p>
    <ErrorAlert title="Mitschnitt nicht geladen" :message="loadError" />
    <p v-if="!overview && !loadError" class="rp-loading">Lade den Mitschnitt …</p>
    <template v-if="overview && state">
      <ErrorAlert title="Nicht gespeichert" :message="settingsForm.error.value" />
      <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p>{{ saved }}</p></div>
      <div class="rp-actions">
        <SwitchField :model-value="overview.enabled" label="Programm mitschneiden" :disabled="settingsForm.busy.value" data-testid="recording-enabled" @update:model-value="toggle" />
        <StatusIcon :state="state.state" :label="state.label" show-label data-testid="recording-state" />
      </div>
      <div v-if="overview.state.message" :class="['bc-alert', { 'bc-alert--bad': state.state === 'error', 'bc-alert--warn': state.state === 'warn' }]" data-testid="recording-message"><p>{{ overview.state.message }}</p></div>
      <p class="rp-hint" data-testid="recording-usage">
        <template v-if="overview.oldest_at">Belegt {{ formatBytes(overview.used_bytes) }}, die älteste Datei ist vom {{ formatDateTime(overview.oldest_at) }}.</template>
        <template v-else>Noch nichts aufgezeichnet.</template>
        <template v-if="overview.free_bytes !== null"> Auf dem Server sind {{ formatBytes(overview.free_bytes) }} frei.</template>
      </p>

      <form class="rp-recording" aria-label="Mitschnitt einstellen" @submit.prevent="saveSettings">
        <div class="rp-stats__fields">
          <div>
            <label class="rp-label" for="recording-stream">Welcher Stream</label>
            <select id="recording-stream" v-model="settings.stream" class="bc-select" :aria-invalid="!!settingsForm.fields.value.stream" :aria-describedby="describedBy(settingsForm.fields.value.stream, 'recording-stream')">
              <option value="">{{ overview.streams[0] ? `Automatisch (${streamLabel(overview.streams[0])})` : 'Automatisch' }}</option>
              <option v-for="stream in overview.streams" :key="stream.template" :value="stream.template">{{ streamLabel(stream) }}</option>
              <option v-if="overview.stream && !overview.streams.some((s) => s.template === overview!.stream)" :value="overview.stream">{{ overview.stream }} (ausgeschaltet)</option>
            </select>
            <FieldError for-id="recording-stream" :message="settingsForm.fields.value.stream" />
          </div>
          <div>
            <label class="rp-label" for="recording-days">Aufbewahren (Tage)</label>
            <input
              id="recording-days" v-model="settings.days" class="bc-input" type="number" inputmode="numeric" min="1" :max="overview.limits.max_days" :placeholder="`${overview.limits.default_days} (Vorgabe)`"
              :aria-invalid="!!settingsForm.fields.value.days" :aria-describedby="describedBy(settingsForm.fields.value.days, 'recording-days', 'recording-legal')"
            />
            <FieldError for-id="recording-days" :message="settingsForm.fields.value.days" />
          </div>
        </div>
        <p v-if="forecast" class="rp-hint" data-testid="recording-forecast">Für {{ effectiveDays }} Tage braucht der Mitschnitt rund {{ formatBytes(forecast.bytes) }}.</p>
        <div v-if="forecast?.warning" class="bc-alert bc-alert--warn" data-testid="recording-forecast-warning"><p>{{ forecast.warning }}</p></div>
        <div class="rp-actions"><button class="bc-button" type="submit" :disabled="settingsForm.busy.value || !changed">Einstellungen speichern</button></div>
      </form>
      <details id="recording-legal" class="rp-guide">
        <summary>Wie lange muss ich aufbewahren?</summary>
        <p>Rundfunkveranstalter in Hamburg und Schleswig-Holstein bewahren ihre Sendungen sechs Wochen auf, in Mecklenburg-Vorpommern drei Monate. Was für deinen Sender gilt, steht im Landesrecht und in deiner Zulassung.</p>
        <p>Wird eine Sendung beanstandet, muss ihre Aufzeichnung bis zur Klärung erhalten bleiben. Lade sie dann herunter: Hier verschwindet sie nach der Frist.</p>
      </details>
    </template>
  </div>

  <section v-if="overview && (recordedDays.length || day)" class="bc-panel__body rp-tab-part rp-recording" aria-labelledby="recording-listen-title">
    <h3 id="recording-listen-title" class="rp-subtitle">Nachhören</h3>
    <form class="rp-recording__times" @submit.prevent="jump">
      <div class="rp-recording__day">
        <label class="rp-label" for="recording-day">Tag</label>
        <select id="recording-day" v-model="day" class="bc-select">
          <option v-if="day && !recordedDays.includes(day)" :value="day">{{ day }}</option>
          <option v-for="entry in recordedDays" :key="entry" :value="entry">{{ dayLabel(entry) }}</option>
        </select>
      </div>
      <div>
        <label class="rp-label" for="recording-jump">Uhrzeit</label>
        <input id="recording-jump" v-model="jumpTime" class="bc-input" type="time" step="1" required :aria-invalid="!!jumpError" :aria-describedby="describedBy(jumpError, 'recording-jump')" />
      </div>
      <button class="bc-button" type="submit" :disabled="!files"><Play aria-hidden="true" />Ab hier anhören</button>
    </form>
    <FieldError for-id="recording-jump" :message="jumpError ?? undefined" />

    <div v-show="playing" class="rp-recording__player" data-testid="recording-player">
      <p>Sendezeit <span class="rp-recording__clock" data-testid="recording-clock">{{ clock }}</span></p>
      <audio ref="player" controls preload="metadata" aria-label="Mitschnitt" @timeupdate="position = player?.currentTime ?? 0" @seeked="position = player?.currentTime ?? 0" @error="onPlayerError"></audio>
      <div class="rp-actions">
        <button class="bc-button bc-button--secondary" type="button" @click="excerptFrom = clock">Ausschnitt beginnt hier</button>
        <button class="bc-button bc-button--secondary" type="button" @click="excerptTo = clock">Ausschnitt endet hier</button>
      </div>
    </div>

    <ErrorAlert title="Tag nicht geladen" :message="dayError" />
    <p v-if="!files && !dayError" class="rp-loading">Lade den Tag …</p>
    <p v-else-if="files && files.files.length === 0" class="rp-empty" data-testid="recording-day-empty">An diesem Tag ist nichts aufgezeichnet. Wähle einen anderen Tag.</p>
    <div v-else-if="files" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Sendezeit</th><th class="bc-hide-narrow">Dauer</th><th class="bc-hide-narrow">Größe</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <template v-for="row in rows" :key="row.kind === 'file' ? row.file.name : row.gap.from">
            <tr v-if="row.kind === 'file'" data-testid="recording-file">
              <td>
                <span class="bc-row-title">{{ wallTime(row.file.from) }}<span class="bc-hide-narrow"> bis {{ wallTime(row.file.to) }}</span></span>
                <span class="bc-row-sub bc-only-narrow">bis {{ wallTime(row.file.to) }} · {{ formatBytes(row.file.bytes) }}</span>
              </td>
              <td class="bc-hide-narrow">{{ formatDuration((Date.parse(row.file.to) - Date.parse(row.file.from)) / 1000) }}</td>
              <td class="bc-hide-narrow">{{ formatBytes(row.file.bytes) }}</td>
              <td>
                <div class="bc-row-actions">
                  <button class="bc-button bc-button--icon bc-button--secondary" type="button" :title="`Ab ${wallTime(row.file.from)} anhören`" @click="play(row.file)">
                    <Play aria-hidden="true" /><span class="bc-sr">Ab {{ wallTime(row.file.from) }} anhören</span>
                  </button>
                  <a class="bc-button bc-button--icon bc-button--secondary" :href="`${row.file.url}?download=1`" download :title="`Datei ab ${wallTime(row.file.from)} herunterladen`">
                    <Download aria-hidden="true" /><span class="bc-sr">Datei ab {{ wallTime(row.file.from) }} herunterladen</span>
                  </a>
                </div>
              </td>
            </tr>
            <tr v-else data-testid="recording-gap">
              <td colspan="4"><StatusIcon state="warn" :label="`Lücke von ${wallTime(row.gap.from)} bis ${wallTime(row.gap.to)}`" show-label /></td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
  </section>

  <section v-if="overview && files && files.files.length" class="bc-panel__body rp-tab-part rp-recording" aria-labelledby="recording-excerpt-title">
    <h3 id="recording-excerpt-title" class="rp-subtitle">Ausschnitt herunterladen</h3>
    <p class="rp-hint">Eine Datei von einer Uhrzeit bis zur anderen, höchstens {{ overview.limits.excerpt_max_minutes }} Minuten. Liegt das Ende vor dem Beginn, gilt der Folgetag.</p>
    <ErrorAlert title="Ausschnitt nicht geladen" :message="excerptForm.error.value" />
    <div v-if="excerptDone" class="bc-alert bc-alert--ok" role="status"><p>{{ excerptDone }}</p></div>
    <form class="rp-recording__times" @submit.prevent="fetchExcerpt">
      <div>
        <label class="rp-label" for="excerpt-from">Von</label>
        <input id="excerpt-from" v-model="excerptFrom" class="bc-input" type="time" step="1" required :aria-invalid="!!excerptForm.fields.value.from" :aria-describedby="describedBy(excerptForm.fields.value.from, 'excerpt-from')" />
        <FieldError for-id="excerpt-from" :message="excerptForm.fields.value.from" />
      </div>
      <div>
        <label class="rp-label" for="excerpt-to">Bis</label>
        <input id="excerpt-to" v-model="excerptTo" class="bc-input" type="time" step="1" required :aria-invalid="!!excerptForm.fields.value.to" :aria-describedby="describedBy(excerptForm.fields.value.to, 'excerpt-to')" />
        <FieldError for-id="excerpt-to" :message="excerptForm.fields.value.to" />
      </div>
      <button class="bc-button" type="submit" :disabled="excerptForm.busy.value"><Download aria-hidden="true" />Ausschnitt herunterladen</button>
      <button v-if="excerptForm.busy.value" class="bc-button bc-button--secondary" type="button" @click="download?.abort()">Abbrechen</button>
    </form>
    <p v-if="progress" role="status">
      <progress :value="progress.loaded" :max="progress.total" aria-label="Ausschnitt wird geladen"></progress>
      {{ percent }} % von {{ formatBytes(progress.total) }}
    </p>
  </section>
</template>
