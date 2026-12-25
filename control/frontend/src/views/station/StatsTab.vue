<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Download, Hourglass } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import LineChart, { type LinePoint } from '@/components/charts/LineChart.vue'
import BarTable, { type BarRow } from '@/components/charts/BarTable.vue'
import WeekGrid from '@/components/charts/WeekGrid.vue'
import ListeningHabits from '@/components/ListeningHabits.vue'
import { api, errorMessage } from '@/api'
import {
  PRESETS, change, formatConcurrent, formatDuration, formatHours, formatInt, formatPercent, presetRange, rangeDays, rowLabel, statsParams,
  type PresetKey, type StatsQuery, type StatsResponse, type StatsRow, type StatsRows, type StatsTotals,
} from '@/lib/stats'
import type { StationDetail, StationStream } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const route = useRoute()
const router = useRouter()

const GROUPS: { key: string; label: string; definition: string }[] = [
  { key: 'region', label: 'Regionen', definition: 'Bundesland oder Region nach der Adresse des Hörers. Die Adresse selbst wird danach verworfen.' },
  { key: 'city', label: 'Städte', definition: 'Stadt nach der Adresse des Hörers; bei Mobilfunk oft der Ort des Netzknotens.' },
  { key: 'channel', label: 'Verbreitungswege', definition: 'Parameter src im Link, sonst erkannt an Referer und Player.' },
  { key: 'site', label: 'Webseiten', definition: 'Die Webseite, auf der der Player eingebaut ist. Apps, Radiogeräte und direkte Links nennen keine und stehen als „direkt oder unbekannt“.' },
  { key: 'stream', label: 'Streams', definition: 'Der Stream, mit dem eine Sitzung begann.' },
  { key: 'player', label: 'Player', definition: 'Erkannt am User-Agent der Verbindung.' },
  { key: 'device', label: 'Geräte', definition: 'Geräteart nach dem User-Agent der Verbindung.' },
  { key: 'show', label: 'Sendungen', definition: 'Termine aus dem Sendeplan, die schon stattfanden und erfasst wurden; Hörer je Termin gemittelt über diese Termine.' },
]

const initial = presetRange('this_month')
const query = ref<StatsQuery>({
  from: String(route.query.from ?? initial.from),
  to: String(route.query.to ?? initial.to),
  stream: String(route.query.stream ?? ''),
  channel: String(route.query.channel ?? ''),
})
const group = ref(GROUPS.some((g) => g.key === route.query.group) ? String(route.query.group) : 'region')
const streams = ref<StationStream[]>([])
const timeline = ref<StatsResponse | null>(null)
const weekday = ref<StatsRows | null>(null)
const breakdown = ref<StatsRows | null>(null)
const error = ref<string | null>(null)
const busy = ref(false)

const channels = computed(() => {
  const names: Record<string, string> = {}
  for (const stream of streams.value) for (const url of stream.urls) names[url.channel] = url.label
  return names
})
const streamNames = computed(() => Object.fromEntries(streams.value.map((stream) => [stream.template, stream.name])))
const unit = computed(() => (rangeDays(query.value.from, query.value.to) <= 2 ? 'hour' : 'day'))
const totals = computed(() => timeline.value?.totals ?? null)
/** Datum des Beginns der Erfassung, wenn sie den Vorzeitraum nicht abdeckt; sonst null. */
const noComparison = computed(() => {
  const since = timeline.value?.recorded_since
  if (!timeline.value || timeline.value.previous || !since) return null
  const [year, month, day] = since.split('-')

  return `${day}.${month}.${year}`
})
/** Uhrzeit, bis zu der ein laufender Zeitraum verglichen wird; null ohne Vergleich oder bei einem abgeschlossenen. */
const comparedUntil = computed(() => {
  const until = timeline.value?.compared_until

  return until && (timeline.value?.previous || timeline.value?.previous_year) ? until.slice(11, 16) : null
})
const empty = computed(() => totals.value !== null && totals.value.sessions === 0)
const groupInfo = computed(() => GROUPS.find((g) => g.key === group.value)!)
const activePreset = computed(() => PRESETS.find((p) => {
  const range = presetRange(p.key)
  return range.from === query.value.from && range.to === query.value.to
})?.key ?? null)

const dayFormat = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit' })
const hourFormat = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit' })
const longDate = new Intl.DateTimeFormat('de-DE', { dateStyle: 'long' })

const points = computed<LinePoint[]>(() => (timeline.value?.rows ?? []).map((row) => {
  const at = unit.value === 'hour' ? new Date(String(row.period)) : new Date(`${row.period}T00:00:00`)
  return {
    label: unit.value === 'hour' ? `${dayFormat.format(at)} ${hourFormat.format(at)}` : dayFormat.format(at),
    value: row.average_concurrent ?? null,
    display: formatConcurrent(row.average_concurrent),
  }
}))

const kpis = computed(() => {
  const now = totals.value
  if (!now || !timeline.value) return []
  const compared = timeline.value.compared ?? now
  const before = timeline.value.previous
  const lastYear = timeline.value.previous_year
  const figure = (key: string, label: string, value: (t: StatsTotals) => number | null, format: (v: number | null) => string, definition: string, kind?: 'day' | 'week' | 'month') => {
    // Ein laufender Tag, eine laufende Woche oder ein laufender Monat hat noch nicht alle Hörer und bekommt deshalb keinen Vergleich.
    const complete = (t: StatsTotals): number | null => kind && t.listeners_running[kind] ? null : value(t)

    return {
      key, label, value: format(value(now)), definition, running: kind ? now.listeners_running[kind] : false,
      previous: before ? change(complete(compared), complete(before)) : null, previousYear: lastYear ? change(complete(compared), complete(lastYear)) : null,
    }
  }
  const min = timeline.value.definitions.min_session_duration_seconds

  return [
    figure('listening_hours', 'Hörstunden', (t) => t.listening_seconds, formatHours, 'Summe der Hördauer im Zeitraum.'),
    figure('sessions', 'Sitzungen', (t) => t.sessions, formatInt, `Gezählte Sitzungen ab ${min} Sekunden, die im Zeitraum beginnen.`),
    figure('average_concurrent', 'Gleichzeitig im Schnitt', (t) => t.average_concurrent, formatConcurrent, 'Hörsekunden geteilt durch die Sekunden des Zeitraums, frühestens ab Beginn der Erfassung.'),
    figure('peak_concurrent', 'Gleichzeitig in der Spitze', (t) => t.peak_concurrent, formatInt, 'Höchster Stand gleichzeitiger Hörer in einer Viertelstunde.'),
    figure('average_duration', 'Hördauer im Schnitt', (t) => t.average_duration_seconds, formatDuration, 'Hörsekunden geteilt durch die Sitzungen, die im Zeitraum liefen. Wer schon vorher zuhörte, zählt mit dem Teil im Zeitraum.'),
    figure('listeners_day', 'Hörer je Tag', (t) => t.listeners.day, formatInt, 'Verschiedene Hörer je Tag, gemittelt über die abgeschlossenen Tage mit Hörern.', 'day'),
    figure('listeners_week', 'Hörer je Woche', (t) => t.listeners.week, formatInt, 'Verschiedene Hörer je Kalenderwoche, gemittelt über die abgeschlossenen Wochen.', 'week'),
    figure('listeners_month', 'Hörer je Monat', (t) => t.listeners.month, formatInt, 'Verschiedene Hörer je Kalendermonat, gemittelt über die abgeschlossenen Monate.', 'month'),
  ]
})

const bars = computed<BarRow[]>(() => (breakdown.value?.rows ?? []).map((row: StatsRow, index) => ({
  key: `${index}:${rowLabel(row, group.value, channels.value)}`,
  label: rowLabel(row, group.value, channels.value),
  share: row.share_percent ?? null,
  cells: group.value === 'show'
    ? [formatInt(Number(row.occurrences ?? 0)), formatHours(row.listening_seconds), formatConcurrent(row.average_concurrent), formatPercent(row.share_percent)]
    : [formatHours(row.listening_seconds), formatInt(row.sessions), formatPercent(row.share_percent)],
})))
const barColumns = computed(() => group.value === 'show'
  ? [groupInfo.value.label, 'Termine', 'Hörstunden', 'Gleichzeitig', 'Anteil']
  : [groupInfo.value.label, 'Hörstunden', 'Sitzungen', 'Anteil'])

function csvUrl(kind: string): string {
  return `/api/stations/${props.station.slug}/stats.csv?${statsParams(query.value, kind)}`
}
const tracksCsv = computed(() => `/api/stations/${props.station.slug}/stats/tracks.csv?${statsParams(query.value)}`)

async function load(): Promise<void> {
  error.value = null
  busy.value = true
  const base = `/api/stations/${props.station.slug}/stats?`
  try {
    const [t, w, b] = await Promise.all([
      api<StatsResponse>('GET', base + statsParams(query.value, unit.value)),
      api<StatsRows>('GET', base + statsParams(query.value, 'weekday', false)),
      api<StatsRows>('GET', base + statsParams(query.value, group.value, false)),
    ])
    timeline.value = t
    weekday.value = w
    breakdown.value = b
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function loadBreakdown(): Promise<void> {
  try {
    breakdown.value = await api<StatsRows>('GET', `/api/stations/${props.station.slug}/stats?${statsParams(query.value, group.value, false)}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function applyPreset(key: PresetKey): void {
  query.value = { ...query.value, ...presetRange(key) }
}

// Zeitraum und Filter stehen in der Adresse, damit sich eine Ansicht als Lesezeichen oder Link weitergeben lässt.
watch(query, () => {
  void router.replace({ query: { ...route.query, ...Object.fromEntries(Object.entries(query.value).filter(([, v]) => v !== '')) } })
  void load()
}, { deep: true })
watch(group, () => {
  void router.replace({ query: { ...route.query, group: group.value } })
  void loadBreakdown()
})

onMounted(async () => {
  void load()
  try {
    streams.value = (await api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`)).streams
  } catch {
    // Ohne Streamliste fehlen nur die Namen in den Filtern; die Zahlen kommen trotzdem.
  }
})
</script>

<template>
  <div class="bc-panel__body rp-stats">
    <form class="rp-stats__filters" aria-label="Zeitraum und Filter" @submit.prevent>
      <div class="rp-segment" role="group" aria-label="Schnellauswahl Zeitraum">
        <button v-for="preset in PRESETS" :key="preset.key" type="button" :aria-pressed="activePreset === preset.key" @click="applyPreset(preset.key)">{{ preset.label }}</button>
      </div>
      <div class="rp-stats__fields">
        <div><label class="rp-label" for="stats-from">Von</label><input id="stats-from" v-model.lazy="query.from" class="bc-input" type="date" required :max="query.to" /></div>
        <div><label class="rp-label" for="stats-to">Bis</label><input id="stats-to" v-model.lazy="query.to" class="bc-input" type="date" required :min="query.from" /></div>
        <div>
          <label class="rp-label" for="stats-stream">Stream</label>
          <select id="stats-stream" v-model="query.stream" class="bc-select">
            <option value="">Alle Streams</option>
            <option v-for="stream in streams" :key="stream.template" :value="stream.template">{{ stream.name }}</option>
          </select>
        </div>
        <div>
          <label class="rp-label" for="stats-channel">Verbreitungsweg</label>
          <select id="stats-channel" v-model="query.channel" class="bc-select">
            <option value="">Alle Wege</option>
            <option v-for="(name, key) in channels" :key="key" :value="key">{{ name }}</option>
          </select>
        </div>
      </div>
    </form>

    <ErrorAlert title="Statistik nicht geladen" :message="error" />
    <p v-if="!timeline && !error" class="rp-loading">Lade die Statistik …</p>

    <template v-if="timeline && totals">
      <p class="rp-hint rp-stats__range" aria-live="polite">
        {{ longDate.format(new Date(`${timeline.from}T00:00:00`)) }} bis {{ longDate.format(new Date(`${timeline.to}T00:00:00`)) }}<span v-if="busy"> · wird aktualisiert …</span>
      </p>
      <p v-if="empty" class="rp-empty" data-testid="stats-empty">Für diesen Zeitraum gibt es noch keine Hördaten.</p>
      <template v-else>
        <div class="bc-kpis rp-stats__kpis">
          <div v-for="kpi in kpis" :key="kpi.key" class="bc-kpi" :data-testid="`kpi-${kpi.key}`">
            <p class="bc-kpi__value">{{ kpi.value }}</p>
            <p class="bc-kpi__label" :title="kpi.definition">{{ kpi.label }}</p>
            <p v-if="kpi.running" class="rp-compare rp-compare--running"><Hourglass aria-hidden="true" />läuft noch</p>
            <p v-if="kpi.previous || kpi.previousYear" class="rp-compare">
              <span v-if="kpi.previous" :class="`rp-compare--${kpi.previous.direction}`">{{ kpi.previous.text }} <span class="rp-muted">Vorzeitraum</span></span>
              <span v-if="kpi.previousYear" :class="`rp-compare--${kpi.previousYear.direction}`">{{ kpi.previousYear.text }} <span class="rp-muted">Vorjahr</span></span>
            </p>
          </div>
        </div>
        <p v-if="noComparison" class="rp-hint" data-testid="stats-no-comparison">Kein Vergleich mit dem Vorzeitraum: Die Erfassung begann am {{ noComparison }}.</p>
        <p v-if="comparedUntil" class="rp-hint" data-testid="stats-compared-until">Der Zeitraum läuft noch. Verglichen wird bis heute, {{ comparedUntil }} Uhr, mit dem früheren Zeitraum bis zur selben Uhrzeit. Dort fehlen die Sitzungen, die damals noch liefen, denn wer heute gerade zuhört, kommt erst am Ende der Verbindung dazu.</p>
        <details class="rp-guide rp-stats__definitions">
          <summary>So wird gezählt</summary>
          <ul>
            <li v-for="kpi in kpis" :key="kpi.key"><strong>{{ kpi.label }}:</strong> {{ kpi.definition }}</li>
            <li>Wer gerade zuhört, kommt dazu, sobald die Verbindung endet. Für Zeiten vor Beginn der Erfassung stehen keine Werte da; eine 0 heißt: Niemand hat gehört.</li>
            <li>Verbindungen mit Pausen bis {{ timeline.definitions.session_merge_gap_seconds }} Sekunden gelten als eine Sitzung. Bots, Rechenzentren und Prüfnetze zählen nicht.</li>
          </ul>
        </details>

        <section class="rp-stats__section" aria-labelledby="stats-timeline">
          <h3 id="stats-timeline" class="rp-subtitle">Gleichzeitige Hörer {{ unit === 'hour' ? 'je Stunde' : 'je Tag' }}</h3>
          <LineChart :points="points" :title="`Gleichzeitige Hörer im Durchschnitt ${unit === 'hour' ? 'je Stunde' : 'je Tag'}`" description="Hörsekunden geteilt durch die Sekunden des Abschnitts. Abschnitte ohne Erfassung bleiben leer." value-label="Gleichzeitig" />
        </section>

        <section v-if="weekday" class="rp-stats__section" aria-labelledby="stats-week">
          <h3 id="stats-week" class="rp-subtitle">Wochenraster</h3>
          <WeekGrid :rows="weekday.rows" title="Wochenraster" />
        </section>

        <ListeningHabits :slug="station.slug" :query="query" :names="{ channel: channels, stream: streamNames }" />

        <section class="rp-stats__section" aria-labelledby="stats-breakdown">
          <div class="rp-stats__head">
            <h3 id="stats-breakdown" class="rp-subtitle">{{ groupInfo.label }}</h3>
            <div>
              <label class="bc-sr" for="stats-group">Aufteilen nach</label>
              <select id="stats-group" v-model="group" class="bc-select">
                <option v-for="g in GROUPS" :key="g.key" :value="g.key">Aufteilen nach {{ g.label }}</option>
              </select>
            </div>
          </div>
          <p class="rp-hint">{{ groupInfo.definition }} Anteil an den Hörstunden.</p>
          <p v-if="bars.length === 0" class="rp-empty">{{ group === 'show' ? 'Im Sendeplan stehen für diesen Zeitraum keine Termine.' : 'Dazu gibt es in diesem Zeitraum keine Daten.' }}</p>
          <BarTable v-else :rows="bars" :columns="barColumns" :caption="`${groupInfo.label}: Hörstunden und Anteil`" />
        </section>
      </template>

      <div class="rp-actions rp-stats__downloads">
        <span class="rp-muted">Als CSV für Excel:</span>
        <a class="bc-button bc-button--secondary" :href="csvUrl('day')" download><Download aria-hidden="true" />Tage</a>
        <a class="bc-button bc-button--secondary" :href="csvUrl('hour')" download><Download aria-hidden="true" />Stunden</a>
        <a class="bc-button bc-button--secondary" :href="csvUrl(group)" download><Download aria-hidden="true" />{{ groupInfo.label }}</a>
        <a class="bc-button bc-button--secondary" :href="tracksCsv" download><Download aria-hidden="true" />Titel</a>
      </div>
    </template>
  </div>
</template>
