<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Download, Pencil } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { describedBy } from '@/lib/fieldError'
import { formatConcurrent, formatDuration, formatHours, formatInt, formatPercent } from '@/lib/stats'
import { useForm } from '@/lib/useForm'
import {
  DETAIL_FIELDS, GAP_LABELS, MISSING_LABELS, USAGE_PRESETS, detailsBody, gapSpan, usageRange,
  type DetailField, type TitleShow, type UsagePresetKey, type UsageSummary, type UsageTitle, type UsageTitles,
} from '@/lib/usageReport'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const route = useRoute()
const router = useRouter()

const SHOWS: { key: TitleShow; label: string; empty: string }[] = [
  { key: 'open', label: 'Unvollständig', empty: 'Zu jedem Titel dieses Zeitraums sind alle Pflichtangaben da.' },
  { key: 'all', label: 'Alle Titel', empty: 'In diesem Zeitraum hat das Sendeprogramm keine Titel gemeldet.' },
  { key: 'spoken', label: 'Keine Musik', empty: 'Kein Eintrag ist als Nachricht, Jingle oder Wortbeitrag markiert.' },
]
const FIELD_LABELS: Record<DetailField, string> = {
  artist: 'Interpret', title: 'Titel', album: 'Album', label: 'Label', label_code: 'Labelcode', isrc: 'ISRC', catalogue_number: 'Katalognummer oder EAN',
}
const FIELD_HINTS: Partial<Record<DetailField, string>> = { label_code: 'LC 01234', isrc: 'DE-A12-26-00001' }

const initial = usageRange('this_month')
const range = ref({ from: String(route.query.from ?? initial.from), to: String(route.query.to ?? initial.to) })
const show = ref<TitleShow>('open')
const search = ref('')
const summary = ref<UsageSummary | null>(null)
const titles = ref<UsageTitles | null>(null)
const error = ref<string | null>(null)
const titlesError = ref<string | null>(null)
const busy = ref(false)
const editing = ref<string | null>(null)
const details = ref<Record<DetailField, string>>(emptyForm())
const noMusic = ref(false)
const form = useForm()
/** Nur die Antwort auf die jüngste Anfrage zählt; ältere kommen bei schnellem Tippen später an. */
let titlesRequest = 0

const base = computed(() => `/api/stations/${props.station.slug}/usage-report`)
const params = computed(() => new URLSearchParams(range.value).toString())
const activePreset = computed(() => USAGE_PRESETS.find((preset) => {
  const candidate = usageRange(preset.key)
  return candidate.from === range.value.from && candidate.to === range.value.to
})?.key ?? null)
const showInfo = computed(() => SHOWS.find((entry) => entry.key === show.value)!)
const country = computed(() => {
  const code = summary.value?.home_country ?? 'DE'
  return new Intl.DisplayNames(['de-DE'], { type: 'region' }).of(code) ?? code
})
const figures = computed(() => {
  const s = summary.value
  if (!s) return []
  const airtime = s.airtime_complete ? 'Zeit, in der Zuspielung oder Reservequelle verbunden war und Ton lieferte.' : 'Unvollständig: Für einen Teil des Zeitraums sind die Verbindungsdaten schon gelöscht (Einstellung „Verbindungen und Stille der Zuspielung“).'

  return [
    { key: 'broadcasts', label: 'Ausstrahlungen', value: formatInt(s.broadcasts), definition: 'Gespielte Titel, die im Zeitraum beginnen. Reißt die Zuspielung mitten im Titel kurz ab, bleibt es eine Ausstrahlung.' },
    { key: 'titles', label: 'Verschiedene Titel', value: formatInt(s.titles), definition: 'Titel mit gleichem Namen zählen einmal.' },
    { key: 'airtime', label: s.airtime_complete ? 'Sendestunden' : 'Sendestunden (unvollständig)', value: formatHours(s.airtime_seconds), definition: airtime },
    { key: 'music', label: 'Musikanteil', value: formatPercent(s.music_percent), definition: 'Spieldauer der Titel geteilt durch die Sendezeit. Nachrichten und Jingles zählen mit, bis du sie als „Keine Musik“ markierst.' },
    { key: 'home', label: `Hörer in ${country.value}`, value: formatConcurrent(s.average_home_listeners), definition: `Hörstunden in ${country.value} geteilt durch die Sendestunden.` },
    { key: 'foreign', label: 'Hörzeit im Ausland', value: formatPercent(s.foreign_percent), definition: `Anteil der Hörstunden außerhalb von ${country.value}, soweit das Land bekannt ist.` },
    { key: 'daily', label: 'Hörer je Tag', value: formatInt(s.listeners_per_day), definition: 'Verschiedene Hörer je Tag, gemittelt über die Tage mit Hörern.' },
  ]
})

function emptyForm(): Record<DetailField, string> {
  return Object.fromEntries(DETAIL_FIELDS.map((field) => [field, ''])) as Record<DetailField, string>
}

function fileUrl(file: 'broadcasts' | 'titles' | 'gaps'): string {
  return `${base.value}/${file}.csv?${params.value}`
}

function subline(title: UsageTitle): string {
  const known = [title.album, title.label, title.label_code, title.isrc ? `ISRC ${title.isrc}` : null, title.catalogue_number]

  return [`${title.broadcasts}× gespielt`, formatDuration(title.played_seconds), ...known.filter(Boolean)].join(' · ')
}

async function loadSummary(): Promise<void> {
  error.value = null
  busy.value = true
  try {
    summary.value = await api<UsageSummary>('GET', `${base.value}?${params.value}`)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function loadTitles(): Promise<void> {
  const request = ++titlesRequest
  titlesError.value = null
  const query = new URLSearchParams({ ...range.value, show: show.value })
  if (search.value.trim()) query.set('search', search.value.trim())
  try {
    const result = await api<UsageTitles>('GET', `${base.value}/titles?${query}`)
    if (request === titlesRequest) titles.value = result
  } catch (e) {
    if (request === titlesRequest) titlesError.value = errorMessage(e)
  }
}

function applyPreset(key: UsagePresetKey): void {
  range.value = usageRange(key)
}

async function edit(title: UsageTitle): Promise<void> {
  editing.value = title.raw_title
  details.value = { ...emptyForm(), ...title.added }
  noMusic.value = !title.is_music
  form.error.value = null
  form.fields.value = {}
  await nextTick()
  document.getElementById('usage-artist')?.focus()
}

async function save(): Promise<void> {
  if (editing.value === null) return
  const body = detailsBody(editing.value, details.value, !noMusic.value)
  const saved = await form.run(() => api<unknown>('PUT', `/api/stations/${props.station.slug}/track-details`, body))
  if (saved === undefined && form.error.value) return
  editing.value = null
  await Promise.all([loadSummary(), loadTitles()])
}

// Der Zeitraum steht in der Adresse, damit sich die Ansicht als Lesezeichen oder Link weitergeben lässt.
watch(range, () => {
  editing.value = null
  void router.replace({ query: { ...route.query, ...range.value } })
  void loadSummary()
  void loadTitles()
}, { deep: true })
watch([show, search], () => {
  editing.value = null
  void loadTitles()
})
onMounted(() => {
  void loadSummary()
  void loadTitles()
})
</script>

<template>
  <div class="bc-panel__body rp-stats">
    <h3 class="rp-subtitle">Sendemeldung für GEMA und GVL</h3>
    <p class="rp-hint">Alle gespielten Titel eines Zeitraums mit Uhrzeit, Spieldauer und den Angaben zum Tonträger. Die GVL erwartet die Meldung bis drei Monate nach Quartalsende. Welches Dateiformat sie annimmt, steht in deinem Vertrag oder im Lizenzportal.</p>
    <form class="rp-stats__filters" aria-label="Zeitraum" @submit.prevent>
      <div class="rp-segment" role="group" aria-label="Schnellauswahl Zeitraum">
        <button v-for="preset in USAGE_PRESETS" :key="preset.key" type="button" :aria-pressed="activePreset === preset.key" @click="applyPreset(preset.key)">{{ preset.label }}</button>
      </div>
      <div class="rp-stats__fields">
        <div><label class="rp-label" for="usage-from">Von</label><input id="usage-from" v-model.lazy="range.from" class="bc-input" type="date" required :max="range.to" /></div>
        <div><label class="rp-label" for="usage-to">Bis</label><input id="usage-to" v-model.lazy="range.to" class="bc-input" type="date" required :min="range.from" /></div>
      </div>
    </form>
    <div class="rp-actions rp-stats__downloads">
      <span class="rp-muted">Als CSV für Excel:</span>
      <a class="bc-button" :href="fileUrl('broadcasts')" download data-testid="usage-broadcasts"><Download aria-hidden="true" />Ausstrahlungen</a>
      <a class="bc-button bc-button--secondary" :href="fileUrl('titles')" download data-testid="usage-titles"><Download aria-hidden="true" />Titel mit Anzahl</a>
      <a class="bc-button bc-button--secondary" :href="fileUrl('gaps')" download data-testid="usage-gaps"><Download aria-hidden="true" />Lücken</a>
    </div>

    <ErrorAlert title="Sendemeldung nicht geladen" :message="error" />
    <p v-if="!summary && !error" class="rp-loading">Lade die Sendemeldung …</p>
    <template v-if="summary">
      <p v-if="busy" class="rp-hint" aria-live="polite">wird aktualisiert …</p>
      <div class="bc-kpis rp-stats__kpis">
        <div v-for="figure in figures" :key="figure.key" class="bc-kpi" :data-testid="`usage-${figure.key}-figure`">
          <p class="bc-kpi__value">{{ figure.value }}</p>
          <p class="bc-kpi__label" :title="figure.definition">{{ figure.label }}</p>
        </div>
      </div>
      <details class="rp-guide rp-stats__definitions">
        <summary>So wird gerechnet</summary>
        <ul>
          <li v-for="figure in figures" :key="figure.key"><strong>{{ figure.label }}:</strong> {{ figure.definition }}</li>
        </ul>
      </details>
    </template>
  </div>

  <section class="bc-panel__body rp-tab-part" aria-labelledby="usage-titles-title">
    <div class="rp-stats__head">
      <h3 id="usage-titles-title" class="rp-subtitle">Angaben zu den Titeln</h3>
      <div class="rp-segment" role="group" aria-label="Welche Titel">
        <button v-for="entry in SHOWS" :key="entry.key" type="button" :aria-pressed="show === entry.key" @click="show = entry.key">
          {{ entry.label }}<template v-if="entry.key === 'open' && summary"> ({{ formatInt(summary.open_titles) }})</template>
        </button>
      </div>
    </div>
    <p class="rp-hint">Was dein Sendeprogramm mitschickt, steht schon da. Fehlendes trägst du einmal je Titel nach; es gilt für alle Ausstrahlungen, auch für künftige.</p>
    <div class="rp-usage__search">
      <label class="rp-label" for="usage-search">Titel suchen</label>
      <input id="usage-search" v-model.lazy.trim="search" class="bc-input" type="search" placeholder="Interpret, Titel, Label oder ISRC" />
    </div>
    <ErrorAlert title="Titel nicht geladen" :message="titlesError" />
    <p v-if="!titles && !titlesError" class="rp-loading">Lade die Titel …</p>
    <p v-else-if="titles && titles.rows.length === 0" class="rp-empty" data-testid="usage-titles-empty">{{ search ? 'Dazu passt kein Titel. Prüfe die Schreibweise oder wähle „Alle Titel“.' : showInfo.empty }}</p>
    <div v-else-if="titles" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Titel</th><th class="bc-hide-narrow">Fehlt noch</th><th v-if="manage"><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="title in titles.rows" :key="title.raw_title" data-testid="usage-title">
            <td v-if="editing === title.raw_title" :colspan="3">
              <form class="rp-usage__form" @submit.prevent="save" @keydown.esc="editing = null">
                <p class="bc-row-title">{{ title.raw_title }}</p>
                <ErrorAlert title="Angaben nicht gespeichert" :message="form.error.value" />
                <div class="rp-usage__fields">
                  <div v-for="field in DETAIL_FIELDS" :key="field">
                    <label class="rp-label" :for="`usage-${field}`">{{ FIELD_LABELS[field] }}</label>
                    <input
                      :id="`usage-${field}`" v-model="details[field]" class="bc-input" :placeholder="title[field] ?? FIELD_HINTS[field] ?? ''" autocomplete="off"
                      :aria-invalid="!!form.fields.value[field]" :aria-describedby="describedBy(form.fields.value[field], `usage-${field}`)"
                    />
                    <FieldError :for-id="`usage-${field}`" :message="form.fields.value[field]" />
                  </div>
                </div>
                <label class="rp-actions"><input v-model="noMusic" type="checkbox" data-testid="usage-no-music" /> Keine Musik (Nachrichten, Jingle, Wortbeitrag): fehlt dann in der Meldung</label>
                <p class="rp-hint">Leere Felder behalten, was das Sendeprogramm liefert.</p>
                <div class="rp-actions">
                  <button class="bc-button" type="submit" :disabled="form.busy.value">Angaben speichern</button>
                  <button class="bc-button bc-button--secondary" type="button" @click="editing = null">Abbrechen</button>
                </div>
              </form>
            </td>
            <template v-else>
              <td>
                <span class="bc-row-title">{{ [title.artist, title.title].filter(Boolean).join(' – ') || title.raw_title }}</span>
                <span class="bc-row-sub">{{ subline(title) }}<span v-if="title.missing.length" class="bc-only-narrow"> · fehlt: {{ title.missing.map((m) => MISSING_LABELS[m] ?? m).join(', ') }}</span></span>
              </td>
              <td class="bc-hide-narrow">
                <StatusIcon v-if="title.missing.length" state="warn" :label="title.missing.map((m) => MISSING_LABELS[m] ?? m).join(', ')" show-label />
                <StatusIcon v-else state="ok" label="Vollständig" />
              </td>
              <td v-if="manage">
                <div class="bc-row-actions">
                  <button class="bc-button bc-button--icon bc-button--secondary" type="button" :title="`Angaben zu ${title.raw_title} ergänzen`" @click="edit(title)">
                    <Pencil aria-hidden="true" /><span class="bc-sr">Angaben zu {{ title.raw_title }} ergänzen</span>
                  </button>
                </div>
              </td>
            </template>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="titles && titles.total > titles.rows.length" class="rp-hint">Hier stehen die {{ formatInt(titles.rows.length) }} meistgespielten von {{ formatInt(titles.total) }} Titeln. Die Suche findet auch die übrigen, die Dateien enthalten alle.</p>
  </section>

  <section v-if="summary" class="bc-panel__body rp-tab-part" aria-labelledby="usage-gaps-title">
    <h3 id="usage-gaps-title" class="rp-subtitle">Lücken</h3>
    <p class="rp-hint">Zeiten ohne gemeldeten Titel und Titel, die auffällig lange liefen. Beides fehlt in der Meldung oder steht dort mit falscher Dauer.</p>
    <p v-if="summary.gaps.total === 0" class="rp-empty" data-testid="usage-gaps-empty">Keine Lücken in diesem Zeitraum.</p>
    <div v-else class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Zeit</th><th class="bc-hide-narrow">Dauer</th><th class="bc-hide-narrow">Grund</th></tr></thead>
        <tbody>
          <tr v-for="gap in summary.gaps.rows" :key="`${gap.from}-${gap.reasons.join()}`" data-testid="usage-gap">
            <td>
              <span class="bc-row-title">{{ gapSpan(gap.from, gap.to) }}</span>
              <span class="bc-row-sub">{{ gap.title }}<span class="bc-only-narrow">{{ gap.title ? ' · ' : '' }}{{ formatDuration(gap.seconds) }} · {{ gap.reasons.map((r) => GAP_LABELS[r]).join(', ') }}</span></span>
            </td>
            <td class="bc-hide-narrow">{{ formatDuration(gap.seconds) }}</td>
            <td class="bc-hide-narrow">{{ gap.reasons.map((r) => GAP_LABELS[r]).join(', ') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="summary.gaps.total > summary.gaps.rows.length" class="rp-hint">Hier stehen die ersten {{ formatInt(summary.gaps.rows.length) }} von {{ formatInt(summary.gaps.total) }} Lücken. Die Datei „Lücken“ enthält alle.</p>
  </section>
</template>
