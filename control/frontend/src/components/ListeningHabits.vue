<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Download } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import BarTable, { type BarRow } from '@/components/charts/BarTable.vue'
import HourColumns from '@/components/charts/HourColumns.vue'
import HourGrid, { type HourRow } from '@/components/charts/HourGrid.vue'
import { api, errorMessage } from '@/api'
import {
  formatDuration, formatHours, formatInt, formatPercent, hourSpan, statsParams,
  type HabitDays, type HabitMedium, type HabitMediumRow, type HabitsResponse, type StatsQuery,
} from '@/lib/stats'

/** Hörgewohnheiten: zu welcher Uhrzeit, wie lange und worüber gehört wird. Zeitraum und Filter kommen von der Statistik. */
const props = defineProps<{
  slug: string
  query: StatsQuery
  /** Anzeigenamen der Wege und Streams nach ihrer Kennung. */
  names: Partial<Record<HabitMedium, Record<string, string>>>
}>()
const route = useRoute()
const router = useRouter()

const DAYS: { key: HabitDays; label: string }[] = [
  { key: 'all', label: 'Alle Tage' },
  { key: 'workdays', label: 'Montag bis Freitag' },
  { key: 'weekend', label: 'Wochenende' },
]
const MEDIA: { key: HabitMedium; label: string; choice: string; one: string; strongest: string }[] = [
  { key: 'device', label: 'Geräte', choice: 'Nach Geräten', one: 'Gerät', strongest: 'Stärkstes Gerät' },
  { key: 'player', label: 'Player', choice: 'Nach Playern', one: 'Player', strongest: 'Stärkster Player' },
  { key: 'channel', label: 'Verbreitungswege', choice: 'Nach Verbreitungswegen', one: 'Verbreitungsweg', strongest: 'Stärkster Weg' },
  { key: 'stream', label: 'Streams', choice: 'Nach Streams', one: 'Stream', strongest: 'Stärkster Stream' },
]

const days = ref<HabitDays>(DAYS.find((d) => d.key === route.query.days)?.key ?? 'all')
const by = ref<HabitMedium>(MEDIA.find((m) => m.key === route.query.by)?.key ?? 'device')
const data = ref<HabitsResponse | null>(null)
const error = ref<string | null>(null)
/** Nummer der jüngsten Anfrage: Eine ältere Antwort, die später eintrifft, überschreibt sie so nicht. */
let latest = 0

/** Aufteilung der gezeigten Zahlen; die Auswahl kann schon weiter sein, während die neuen laden. */
const medium = computed(() => MEDIA.find((m) => m.key === (data.value?.by ?? by.value))!)
const empty = computed(() => data.value !== null && data.value.media.length === 0)

function mediumName(row: HabitMediumRow): string {
  if (row.medium === null) return `Weitere (${row.others})`

  return props.names[medium.value.key]?.[row.medium] ?? (row.medium || 'unbekannt')
}

const strongestHour = computed(() => {
  const hours = (data.value?.hours ?? []).filter((h) => (h.average_concurrent ?? 0) > 0)

  return hours.length === 0 ? null : hours.reduce((a, b) => (b.average_concurrent! > a.average_concurrent! ? b : a))
})
const strongestMedium = computed(() => data.value?.media.find((row) => row.medium !== null && row.medium !== '') ?? null)

const durationBars = computed<BarRow[]>(() => (data.value?.durations ?? []).map((row) => ({
  key: row.duration, label: row.duration, share: row.sessions_percent,
  cells: [formatInt(row.sessions), formatHours(row.listening_seconds), formatPercent(row.sessions_percent)],
})))
const mediumBars = computed<BarRow[]>(() => (data.value?.media ?? []).map((row, index) => ({
  key: `${index}:${mediumName(row)}`, label: mediumName(row), share: row.share_percent,
  cells: [formatHours(row.listening_seconds), formatInt(row.sessions), formatDuration(row.typical_duration_seconds), hourSpan(row.strongest_hour), formatPercent(row.share_percent)],
})))
const mediumHours = computed<HourRow[]>(() => (data.value?.media ?? []).map((row, index) => ({
  key: `${index}:${mediumName(row)}`, label: mediumName(row), values: row.hours, texts: row.hours.map(formatHours),
  titles: row.hours.map((seconds, hour) => `${mediumName(row)}, ${hourSpan(hour)}: ${formatHours(seconds)} Hörstunden`),
})))

const parameters = computed(() => `${statsParams(props.query)}&days=${days.value}&by=${by.value}`)
const csvUrl = (table: string): string => `/api/stations/${props.slug}/stats/habits.csv?${parameters.value}&table=${table}`

async function load(): Promise<void> {
  const request = ++latest
  error.value = null
  try {
    const answer = await api<HabitsResponse>('GET', `/api/stations/${props.slug}/stats/habits?${parameters.value}`)
    if (request === latest) data.value = answer
  } catch (e) {
    if (request === latest) error.value = errorMessage(e)
  }
}

watch(parameters, () => void load())
watch([days, by], () => void router.replace({ query: { ...route.query, days: days.value, by: by.value } }))
onMounted(() => void load())
</script>

<template>
  <section class="rp-stats__section rp-habits" aria-labelledby="stats-habits">
    <div class="rp-stats__head">
      <h3 id="stats-habits" class="rp-subtitle">Hörgewohnheiten</h3>
      <div class="rp-segment" role="group" aria-label="Tage der Hörgewohnheiten">
        <button v-for="choice in DAYS" :key="choice.key" type="button" :aria-pressed="days === choice.key" @click="days = choice.key">{{ choice.label }}</button>
      </div>
    </div>
    <ErrorAlert title="Hörgewohnheiten nicht geladen" :message="error" />
    <p v-if="!data && !error" class="rp-loading">Lade die Hörgewohnheiten …</p>
    <p v-if="empty" class="rp-empty" data-testid="habits-empty">An diesen Tagen hat im gewählten Zeitraum niemand gehört. Wähle andere Tage oder einen längeren Zeitraum.</p>

    <template v-else-if="data">
      <div class="bc-kpis rp-stats__kpis rp-habits__kpis">
        <div class="bc-kpi" data-testid="habit-hour">
          <p class="bc-kpi__value">{{ strongestHour ? hourSpan(strongestHour.hour) : '–' }}</p>
          <p class="bc-kpi__label">Stärkste Stunde</p>
        </div>
        <div class="bc-kpi" data-testid="habit-duration">
          <p class="bc-kpi__value">{{ formatDuration(data.typical_duration_seconds) }}</p>
          <p class="bc-kpi__label" title="Die Hälfte der Sitzungen dauerte kürzer, die andere länger.">Typische Hördauer</p>
        </div>
        <div class="bc-kpi" data-testid="habit-medium">
          <p class="bc-kpi__value">{{ strongestMedium ? mediumName(strongestMedium) : 'unbekannt' }}</p>
          <p class="bc-kpi__label">{{ medium.strongest }}</p>
          <p v-if="strongestMedium" class="rp-compare rp-compare--flat">{{ formatPercent(strongestMedium.share_percent) }} der Hörzeit</p>
        </div>
      </div>

      <h4 class="rp-habits__title">Wann gehört wird</h4>
      <p class="rp-hint">Gleichzeitige Hörer im Durchschnitt je Stunde des Tages.</p>
      <HourColumns :hours="data.hours" title="Gleichzeitige Hörer im Durchschnitt je Stunde des Tages" />

      <h4 class="rp-habits__title">Wie lange gehört wird</h4>
      <p class="rp-hint">Sitzungen, die im Zeitraum begannen, nach ihrer ganzen Dauer. Bei der typischen Hördauer hörte die Hälfte kürzer und die andere länger.</p>
      <BarTable :rows="durationBars" :columns="['Hördauer', 'Sitzungen', 'Hörstunden', 'Anteil der Sitzungen']" caption="Sitzungen nach Hördauer" />

      <div class="rp-stats__head">
        <h4 class="rp-habits__title">Worüber gehört wird</h4>
        <div>
          <label class="bc-sr" for="habits-by">Medium</label>
          <select id="habits-by" v-model="by" class="bc-select">
            <option v-for="choice in MEDIA" :key="choice.key" :value="choice.key">{{ choice.choice }}</option>
          </select>
        </div>
      </div>
      <BarTable :rows="mediumBars" :columns="[medium.one, 'Hörstunden', 'Sitzungen', 'Typische Hördauer', 'Stärkste Stunde', 'Anteil der Hörzeit']" :caption="`${medium.label}: Hörstunden, Sitzungen, typische Hördauer und stärkste Stunde`" />
      <figure class="rp-week">
        <HourGrid :rows="mediumHours" :caption="`Hörstunden je ${medium.one} und Stunde des Tages`" :head="medium.one" scale="row" wide />
        <figcaption class="rp-hint">Jede Zeile für sich: Die kräftigste Farbe zeigt ihre stärkste Stunde.</figcaption>
      </figure>

      <div class="rp-actions rp-stats__downloads">
        <span class="rp-muted">Als CSV für Excel:</span>
        <a class="bc-button bc-button--secondary" :href="csvUrl('hours')" download><Download aria-hidden="true" />Uhrzeiten</a>
        <a class="bc-button bc-button--secondary" :href="csvUrl('durations')" download><Download aria-hidden="true" />Hördauer</a>
        <a class="bc-button bc-button--secondary" :href="csvUrl('media')" download><Download aria-hidden="true" />{{ medium.label }}</a>
        <a class="bc-button bc-button--secondary" :href="csvUrl('media_hours')" download><Download aria-hidden="true" />{{ medium.label }} je Stunde</a>
      </div>
    </template>
  </section>
</template>
