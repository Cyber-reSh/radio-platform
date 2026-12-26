<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { PRESETS, formatDuration, formatHours, formatInt, formatPercent, presetRange, type PresetKey } from '@/lib/stats'
import { useForm } from '@/lib/useForm'
import { embedCode, ladderLines, qualityLabel, videoStatus } from '@/lib/video'
import type { StationDetail, VideoState, VideoStats } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()

const state = ref<VideoState | null>(null)
const stateError = ref<string | null>(null)
const ladder = ref('')
const notice = ref<string | null>(null)
const preview = ref(false)
const { busy, error, fields, run } = useForm()

const range = ref(presetRange('this_month'))
const stats = ref<VideoStats | null>(null)
const statsError = ref<string | null>(null)
const activePreset = computed<PresetKey | null>(() => PRESETS.find((p) => {
  const r = presetRange(p.key)
  return r.from === range.value.from && r.to === range.value.to
})?.key ?? null)
const status = computed(() => state.value && videoStatus(state.value))
const kpis = computed(() => stats.value && [
  { key: 'viewers', label: 'Zuschauer', value: formatInt(stats.value.totals.viewers), title: 'Verschiedene Zuschauer im Zeitraum' },
  { key: 'sessions', label: 'Sitzungen', value: formatInt(stats.value.totals.sessions), title: `Gezählt ab ${formatDuration(stats.value.definitions.min_session_duration_seconds)} Sehdauer` },
  { key: 'watch', label: 'Stunden gesehen', value: formatHours(stats.value.totals.watch_seconds), title: 'Sehdauer aller gezählten Sitzungen' },
  { key: 'average', label: 'Dauer je Sitzung', value: formatDuration(stats.value.totals.average_duration_seconds), title: 'Mittlere Sehdauer einer Sitzung' },
  { key: 'peak', label: 'gleichzeitig am Höchststand', value: formatInt(stats.value.totals.peak_concurrent), title: 'Höchste Zahl gleichzeitiger Zuschauer' },
])

function take(next: VideoState): void {
  state.value = next
  ladder.value = (next.ladder ?? []).join('\n')
}

async function loadState(): Promise<void> {
  if (!props.manage) return
  try {
    take(await api<VideoState>('GET', `/api/stations/${props.station.slug}/video`))
  } catch (e) {
    stateError.value = errorMessage(e)
  }
}

async function loadStats(): Promise<void> {
  statsError.value = null
  try {
    stats.value = await api<VideoStats>('GET', `/api/stations/${props.station.slug}/video/stats?from=${range.value.from}&to=${range.value.to}`)
  } catch (e) {
    statsError.value = errorMessage(e)
  }
}

async function setEnabled(enabled: boolean): Promise<void> {
  notice.value = null
  if (!enabled && state.value?.connected) {
    const ok = await confirmAction({
      title: 'Video ausschalten?',
      lines: ['Der Sender überträgt gerade Bild. Nach dem Ausschalten endet die Übertragung, und die Zuschauer sehen kein Bild mehr.', 'Der Hörfunk läuft unverändert weiter.'],
      confirmLabel: 'Video ausschalten',
      tone: 'danger',
    })
    if (!ok) return
  }
  const result = await run(() => api<VideoState>('PATCH', `/api/stations/${props.station.slug}/video`, { enabled }))
  if (result === undefined) return
  take(result)
  notice.value = enabled ? 'Video ist eingeschaltet. Sobald dein Sendeprogramm Bild schickt, sehen es die Zuschauer.' : 'Video ist ausgeschaltet.'
}

async function newKey(): Promise<void> {
  notice.value = null
  if (state.value?.key_set) {
    const ok = await confirmAction({
      title: 'Neuen Streamschlüssel erzeugen?',
      lines: ['Der bisherige Schlüssel gilt danach nicht mehr. Trag den neuen im Sendeprogramm ein, bevor du das nächste Mal sendest.', 'Eine laufende Übertragung bleibt bis zum nächsten Verbinden bestehen.'],
      confirmLabel: 'Neuen Schlüssel erzeugen',
      tone: 'danger',
    })
    if (!ok) return
  }
  const result = await run(() => api<VideoState & { message: string }>('POST', `/api/stations/${props.station.slug}/video/key`))
  if (result === undefined) return
  take(result)
  notice.value = result.message
}

async function saveLadder(): Promise<void> {
  notice.value = null
  const lines = ladderLines(ladder.value)
  const result = await run(() => api<VideoState>('PATCH', `/api/stations/${props.station.slug}/video`, { ladder: lines.length ? lines : null }))
  if (result === undefined) return
  take(result)
  notice.value = lines.length ? 'Die Qualitäten sind gespeichert. Sie gelten ab der nächsten Übertragung.' : 'Der Sender nutzt wieder die Qualitäten der Plattform. Sie gelten ab der nächsten Übertragung.'
}

watch(range, () => void loadStats(), { deep: true })
onMounted(() => {
  void loadState()
  void loadStats()
})
</script>

<template>
  <div class="bc-panel__body rp-video">
    <template v-if="manage">
      <ErrorAlert title="Video nicht geladen" :message="stateError" />
      <ErrorAlert title="Nicht übernommen" :message="error" />
      <div v-if="notice" class="bc-alert bc-alert--ok" role="status" data-testid="video-notice"><p class="bc-alert__title">Übernommen</p><p>{{ notice }}</p></div>
      <p v-if="!state && !stateError" class="rp-loading">Lade den Stand von Video …</p>

      <template v-if="state && status">
        <div v-if="!state.available" class="bc-alert bc-alert--warn" role="status" data-testid="video-unavailable">
          <p class="bc-alert__title">Video ist auf dieser Plattform nicht eingerichtet</p>
          <p>{{ state.unavailable_reason }}</p>
        </div>
        <div v-if="state.last_rejected" class="bc-alert bc-alert--warn" role="status" data-testid="video-rejected">
          <p class="bc-alert__title">Letzte Anmeldung abgelehnt{{ state.last_rejected.at ? ` (${formatDateTime(state.last_rejected.at)})` : '' }}</p>
          <p>{{ state.last_rejected.message }}</p>
        </div>

        <div class="rp-grid-2">
          <section class="rp-stack" aria-labelledby="video-state-title">
            <h3 id="video-state-title" style="margin: 0">Bild des Senders</h3>
            <p class="rp-video__state" data-testid="video-status"><StatusIcon :state="status.state" :label="status.label" show-label /></p>
            <p v-if="state.connected && state.connected_at" class="rp-hint" style="margin: 0">Verbunden seit {{ formatDateTime(state.connected_at) }}{{ state.protocol ? ` über ${state.protocol.toUpperCase()}` : '' }}.</p>
            <div>
              <span id="video-enabled-label" class="rp-label">Video eingeschaltet</span>
              <SwitchField :model-value="state.enabled" label="Video eingeschaltet" :disabled="busy || (!state.enabled && (!state.available || !state.key_set))" aria-labelledby="video-enabled-label" data-testid="video-enabled" @update:model-value="setEnabled" />
              <p v-if="!state.key_set" class="rp-hint">Erzeuge zuerst einen Streamschlüssel; danach lässt sich Video einschalten.</p>
              <p v-else class="rp-hint">Eingeschaltet nimmt die Plattform Bild von deinem Sendeprogramm an und zeigt es den Zuschauern. Der Hörfunk bleibt davon unberührt.</p>
            </div>
            <form class="rp-stack" @submit.prevent="saveLadder">
              <div>
                <label for="video-ladder">Eigene Qualitäten</label>
                <textarea id="video-ladder" v-model="ladder" class="bc-textarea rp-mono" rows="3" :placeholder="state.platform_ladder.join('\n')" :aria-invalid="!!fields.ladder" :aria-describedby="describedBy(fields.ladder, 'video-ladder', 'video-ladder-hint')" data-testid="video-ladder"></textarea>
                <FieldError for-id="video-ladder" :message="fields.ladder" />
                <p id="video-ladder-hint" class="rp-hint">Eine Qualität je Zeile als Bildhöhe und Bitrate in kbit/s, etwa 720:3000. Leer gelten die Qualitäten der Plattform: {{ state.platform_ladder.map(qualityLabel).join(', ') }}. Jede Qualität kostet Rechenzeit beim Kodieren.</p>
              </div>
              <div class="rp-actions"><button class="bc-button bc-button--secondary" type="submit" :disabled="busy">Qualitäten speichern</button></div>
            </form>
          </section>

          <section aria-labelledby="video-ingest-title">
            <h3 id="video-ingest-title" style="margin-top: 0">Diese Daten trägst du im Sendeprogramm ein</h3>
            <dl class="rp-facts" data-testid="video-ingest">
              <dt>Server (RTMP)</dt><dd><CopyField :value="state.ingest.rtmp.server" label="Server" /></dd>
              <dt>Streamschlüssel</dt>
              <dd>
                <CopyField :value="state.ingest.rtmp.stream_key" label="Streamschlüssel" :secret="!!state.key" />
                <p class="rp-hint">In OBS unter Einstellungen → Stream: Dienst „Benutzerdefiniert“, dann Server und Streamschlüssel.</p>
              </dd>
              <dt>Adresse (SRT)</dt>
              <dd>
                <CopyField :value="state.ingest.srt.url" label="SRT-Adresse" :secret="!!state.key" />
                <p class="rp-hint">Für Sendeprogramme und Geräte, die SRT sprechen.</p>
              </dd>
            </dl>
            <p v-if="!state.key" class="rp-hint" data-testid="video-key-hidden">{{ state.key_set ? 'Der Schlüssel stand nur beim Erzeugen hier. Ist er verloren, erzeuge einen neuen.' : 'Noch gibt es keinen Streamschlüssel.' }}</p>
            <div class="rp-actions" style="margin-top: 12px">
              <button class="bc-button bc-button--secondary" type="button" :disabled="busy" data-testid="video-new-key" @click="newKey">{{ state.key_set ? 'Neuen Streamschlüssel erzeugen' : 'Streamschlüssel erzeugen' }}</button>
            </div>
          </section>
        </div>

        <hr class="rp-rule" />
        <section class="rp-grid-2" aria-labelledby="video-watch-title">
          <div class="rp-stack">
            <h3 id="video-watch-title" style="margin: 0">Hier sehen die Zuschauer das Bild</h3>
            <dl class="rp-facts" data-testid="video-watch">
              <dt>Seite</dt><dd><CopyField :value="state.page_url" label="Adresse der Seite" /></dd>
              <dt>Einbetten</dt>
              <dd>
                <CopyField :value="embedCode(state.page_url, station.name)" label="Code zum Einbetten" />
                <p class="rp-hint">Füg den Code in deine Website ein. Das Bild passt sich der Breite der Seite an.</p>
              </dd>
              <dt>HLS-Hauptliste</dt>
              <dd>
                <CopyField :value="state.watch_url" label="Adresse der HLS-Hauptliste" />
                <p class="rp-hint">Für eigene Player und Apps. Das Bild kommt rund 10 bis 20 Sekunden später an, als du es sendest.</p>
              </dd>
            </dl>
          </div>
          <div>
            <div v-if="preview" class="rp-video__frame"><iframe :src="`${state.page_url}?src=preview`" :title="`Live-Bild von ${station.name}`" allow="autoplay; fullscreen" allowfullscreen data-testid="video-preview"></iframe></div>
            <p v-else class="rp-empty rp-video__placeholder">{{ state.enabled ? 'Die Vorschau zeigt das Bild so, wie es die Zuschauer sehen.' : 'Schalte Video ein, dann zeigt die Vorschau das Bild.' }}</p>
            <div class="rp-actions" style="margin-top: 12px">
              <button class="bc-button bc-button--secondary" type="button" :disabled="!state.enabled" :aria-pressed="preview" data-testid="video-preview-toggle" @click="preview = !preview">{{ preview ? 'Vorschau schließen' : 'Vorschau zeigen' }}</button>
            </div>
          </div>
        </section>
        <hr class="rp-rule" />
      </template>
    </template>

    <section class="rp-stats" aria-labelledby="video-stats-title">
      <h3 id="video-stats-title" style="margin: 0">Zuschauer</h3>
      <form class="rp-stats__filters" aria-label="Zeitraum der Zuschauerzahlen" @submit.prevent>
        <div class="rp-segment" role="group" aria-label="Schnellauswahl Zeitraum">
          <button v-for="preset in PRESETS" :key="preset.key" type="button" :aria-pressed="activePreset === preset.key" @click="range = presetRange(preset.key)">{{ preset.label }}</button>
        </div>
        <div class="rp-stats__fields">
          <div><label class="rp-label" for="video-from">Von</label><input id="video-from" v-model.lazy="range.from" class="bc-input" type="date" required :max="range.to" /></div>
          <div><label class="rp-label" for="video-to">Bis</label><input id="video-to" v-model.lazy="range.to" class="bc-input" type="date" required :min="range.from" /></div>
        </div>
      </form>
      <ErrorAlert title="Zuschauerzahlen nicht geladen" :message="statsError" />
      <p v-if="!stats && !statsError" class="rp-loading">Lade die Zuschauerzahlen …</p>
      <template v-if="stats && kpis">
        <p v-if="stats.totals.sessions === 0 && stats.days.length === 0" class="rp-empty" data-testid="video-stats-empty">In diesem Zeitraum hat niemand zugesehen. Gezählt wird, wer mindestens {{ formatDuration(stats.definitions.min_session_duration_seconds) }} zusieht.</p>
        <template v-else>
          <div class="bc-kpis rp-stats__kpis">
            <div v-for="kpi in kpis" :key="kpi.key" class="bc-kpi" :data-testid="`video-kpi-${kpi.key}`">
              <p class="bc-kpi__value">{{ kpi.value }}</p>
              <p class="bc-kpi__label" :title="kpi.title">{{ kpi.label }}</p>
            </div>
          </div>
          <p class="rp-hint" style="margin: 0">Zuschauer stehen neben der Hörerstatistik und gehen in keine Zahl des Hörfunks ein.</p>
          <div class="rp-grid-2">
            <div>
              <h4 class="rp-video__sub">Qualitäten</h4>
              <div class="bc-table-wrap">
                <table class="bc-table" data-testid="video-qualities">
                  <thead><tr><th>Qualität</th><th class="bc-hide-narrow">Segmente</th><th class="bc-hide-narrow">Anteil</th></tr></thead>
                  <tbody>
                    <tr v-for="row in stats.qualities" :key="row.quality">
                      <td><span class="bc-row-title">{{ row.quality }}</span><span class="bc-row-sub bc-only-narrow">{{ formatPercent(row.share_percent) }} · {{ formatInt(row.segments) }} Segmente</span></td>
                      <td class="bc-hide-narrow">{{ formatInt(row.segments) }}</td>
                      <td class="bc-hide-narrow">{{ formatPercent(row.share_percent) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div>
              <h4 class="rp-video__sub">Tage</h4>
              <div class="bc-table-wrap">
                <table class="bc-table" data-testid="video-days">
                  <thead><tr><th>Tag</th><th class="bc-hide-narrow">Zuschauer</th><th class="bc-hide-narrow">Sitzungen</th><th class="bc-hide-narrow">Stunden</th></tr></thead>
                  <tbody>
                    <tr v-for="day in stats.days" :key="day.day">
                      <td><span class="bc-row-title">{{ day.day.split('-').reverse().join('.') }}</span><span class="bc-row-sub bc-only-narrow">{{ formatInt(day.viewers) }} Zuschauer · {{ formatInt(day.sessions) }} Sitzungen · {{ formatHours(day.watch_seconds) }} Std.</span></td>
                      <td class="bc-hide-narrow">{{ formatInt(day.viewers) }}</td>
                      <td class="bc-hide-narrow">{{ formatInt(day.sessions) }}</td>
                      <td class="bc-hide-narrow">{{ formatHours(day.watch_seconds) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </template>
      </template>
    </section>
  </div>
</template>

<style scoped>
.rp-video__state { margin: 0; }
.rp-video__sub { margin: 0 0 8px; }
.rp-video__frame { aspect-ratio: 16 / 9; background: #000; border-radius: 8px; overflow: hidden; }
.rp-video__frame iframe { display: block; width: 100%; height: 100%; border: 0; }
.rp-video__placeholder { aspect-ratio: 16 / 9; display: grid; place-items: center; margin: 0; }
</style>
