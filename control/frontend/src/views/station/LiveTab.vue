<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import CoverThumb from '@/components/CoverThumb.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { RETRY_SECONDS, startPolling } from '@/lib/polling'
import { session } from '@/session'
import type { EncoderState, LiveResponse, StationDetail, State } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const data = ref<LiveResponse | null>(null)
const error = ref('')
const now = ref(Date.now())
let stopPolling: (() => void) | undefined
let clock: ReturnType<typeof setInterval> | undefined

const ENCODER: Record<EncoderState, { state: State; label: string }> = {
  running: { state: 'ok', label: 'Encoder läuft' },
  restarting: { state: 'warn', label: 'Encoder startet neu' },
  stopped: { state: 'error', label: 'Encoder gestoppt' },
  unknown: { state: 'off', label: 'Zustand des Encoders unbekannt' },
}

/** Eine abgeholte Quelle hat kein Sendeprogramm: Dort holt die Plattform den Stream selbst. */
const pull = computed(() => props.station.source_mode === 'pull')
const silent = computed(() => !!live.value?.source_connected && !!live.value.source_silent)
const onAir = computed<{ state: State; label: string } | null>(() => {
  switch (live.value?.on_air) {
    case 'main': return { state: 'ok', label: 'Zuspielung' }
    case 'reserve': return { state: 'warn', label: 'Reservequelle' }
    case 'fallback': return { state: 'error', label: props.station.fallback ? `Ersatzprogramm „${props.station.fallback.name}“` : 'Stille, es ist kein Ersatzprogramm hinterlegt' }
    default: return null
  }
})
const reserve = computed<{ state: State; label: string } | null>(() => {
  switch (live.value?.reserve_state) {
    case 'ready': return { state: 'ok', label: 'steht bereit' }
    case 'silent': return { state: 'warn', label: 'verbunden, es kommt nur Stille' }
    case 'disconnected': return { state: 'warn', label: props.station.reserve_mode === 'pull' ? 'Stream nicht erreichbar' : 'Sendeprogramm nicht verbunden' }
    default: return null
  }
})
const sourceLabel = computed(() => {
  const connected = live.value?.source_connected
  if (pull.value) {
    if (silent.value) return 'Stream der Quelle liefert nur Stille'
    return connected ? 'Stream der Quelle wird abgeholt' : 'Stream der Quelle nicht erreichbar'
  }
  if (silent.value) return 'Sendeprogramm verbunden, es kommt nur Stille'

  return connected ? 'Sendeprogramm verbunden' : 'Zuspielung getrennt'
})

async function load(): Promise<number> {
  try {
    data.value = await api<LiveResponse>('GET', `/api/stations/${props.station.slug}/live`)
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }

  return data.value?.refresh_seconds ?? RETRY_SECONDS
}

onMounted(() => {
  stopPolling = startPolling(load)
  clock = setInterval(() => (now.value = Date.now()), 1000)
})
onBeforeUnmount(() => {
  stopPolling?.()
  clearInterval(clock)
})

const live = computed(() => data.value?.live ?? null)
const age = computed(() => (live.value?.updated_at ? Math.max(0, Math.round((now.value - Date.parse(live.value.updated_at)) / 1000)) : null))
const stale = computed(() => age.value !== null && data.value !== null && age.value > data.value.stale_after_seconds)
const encoder = computed(() => ENCODER[live.value?.encoder_state ?? 'unknown'])
const declared = computed(() => props.station.source_codec.toUpperCase())
/** „3 Störungen in den letzten 24 Stunden, zuletzt 21.12.2026, 14:05“ */
/** „12 abgelehnte Anmeldungen in den letzten 24 Stunden, zuletzt 21.12.2026, 14:05 von 203.0.113.9“ */
const rejectedLabel = computed(() => {
  const count = live.value?.rejected_logins ?? 0
  const hours = live.value?.rejected_login_hours ?? 24
  const window = hours === 1 ? 'in der letzten Stunde' : `in den letzten ${hours} Stunden`
  const last = live.value?.last_rejected_at ? `, zuletzt ${formatDateTime(live.value.last_rejected_at)}` : ''
  const from = live.value?.last_rejected_address ? ` von ${live.value.last_rejected_address}` : ''
  return `${count === 1 ? '1 abgelehnte Anmeldung' : `${count} abgelehnte Anmeldungen`} ${window}${last}${from}`
})
const streamErrorLabel = computed(() => {
  const count = live.value?.stream_errors ?? 0
  const hours = live.value?.stream_error_hours ?? 24
  const window = hours === 1 ? 'in der letzten Stunde' : `in den letzten ${hours} Stunden`
  const last = live.value?.last_stream_error_at ? `, zuletzt ${formatDateTime(live.value.last_stream_error_at)}` : ''
  return `${count === 1 ? '1 Störung' : `${count} Störungen`} ${window}${last}`
})

function ageText(seconds: number): string {
  if (seconds < 90) return `vor ${seconds} Sekunden`
  if (seconds < 5400) return `vor ${Math.round(seconds / 60)} Minuten`
  return `vor ${Math.round(seconds / 3600)} Stunden`
}

const number = new Intl.NumberFormat('de-DE')
</script>

<template>
  <div class="bc-panel__body rp-live">
    <ErrorAlert title="Live-Daten nicht geladen" :message="error" />

    <p v-if="!data && !error" class="rp-loading" role="status">Lade die Live-Daten …</p>
    <p v-if="data && !live" class="rp-empty" data-testid="live-empty">
      Für diesen Sender liegen noch keine Live-Daten vor. Die Plattform fragt Icecast und den Encoder alle {{ data.refresh_seconds }} Sekunden ab,
      die Zahlen erscheinen hier von selbst.
      <template v-if="session.user?.is_operator">Bleibt die Anzeige leer, läuft die Live-Abfrage nicht: Prüfe den Dienst <code class="rp-mono">worker</code> im Betrieb.</template>
      <template v-else>Bleibt die Anzeige leer, gib dem Betreiber Bescheid.</template>
    </p>

    <template v-if="live">
      <div v-if="stale" class="bc-alert bc-alert--warn" role="status" data-testid="live-stale">
        <p class="bc-alert__title">Die Live-Daten sind veraltet</p>
        <p>Der letzte Stand ist {{ ageText(age ?? 0) }} entstanden. Icecast antwortet gerade nicht; die Zahlen unten zeigen den letzten bekannten Stand.</p>
      </div>
      <div v-if="live.encoder_fallback" class="bc-alert bc-alert--warn" role="status" data-testid="live-fallback">
        <p class="bc-alert__title">Die letzte Änderung läuft nicht</p>
        <p>
          Der Encoder startet mit den aktuellen Einstellungen nicht ({{ live.encoder_fallback }}). Der Sender läuft mit der vorherigen Fassung weiter.
          Nimm zurück, was zuletzt an Streams, Zuspielung, Weitergaben oder Klang geändert wurde, oder trag einen anderen Wert ein.
          <template v-if="session.user?.is_operator">Den genauen Grund zeigt das Protokoll des Dienstes <code class="rp-mono">encoder</code>.</template>
        </p>
      </div>
      <div v-if="live.source_format_mismatch && live.detected_format" class="bc-alert bc-alert--warn" role="status" data-testid="live-mismatch">
        <p class="bc-alert__title">Die Zuspielung kommt in einem anderen Format</p>
        <p>
          Die Zuspielung kommt als {{ live.detected_format }}, eingetragen ist {{ declared }}. Der {{ declared }}-Stream wird deshalb neu kodiert.
          Passe das Format im Reiter „Zuspielung“ an.
        </p>
      </div>

      <div class="bc-kpis">
        <div class="bc-kpi"><p class="bc-kpi__value" data-testid="live-total">{{ number.format(live.listeners_total) }}</p><p class="bc-kpi__label">Hörer jetzt</p></div>
        <div class="bc-kpi"><p class="bc-kpi__value">{{ number.format(live.peak_today) }}</p><p class="bc-kpi__label">Spitze heute</p></div>
        <div v-for="stream in data?.streams ?? []" :key="stream.template" class="bc-kpi">
          <p class="bc-kpi__value">{{ number.format(stream.listeners) }}</p><p class="bc-kpi__label">{{ stream.name }}</p>
        </div>
      </div>

      <dl class="rp-facts">
        <template v-if="onAir">
          <dt>Auf Sendung</dt>
          <dd><StatusIcon :state="onAir.state" :label="onAir.label" show-label data-testid="live-on-air" /></dd>
        </template>
        <dt>Zuspielung</dt>
        <dd>
          <StatusIcon :state="live.source_connected && !silent ? 'ok' : 'error'" :label="sourceLabel" show-label data-testid="live-source" />
          <span v-if="silent" class="rp-hint" data-testid="live-silence-hint">
            · Bis wieder Ton kommt, läuft {{ live.on_air === 'reserve' ? 'die Reservequelle' : 'das Ersatzprogramm' }}.
            <template v-if="pull">Prüfe, ob du etwas hörst, wenn du die eingetragene Adresse in einem Player öffnest.</template>
            <template v-else>Prüfe, ob im Sendeprogramm ein Titel läuft und der richtige Ausgang gewählt ist.</template>
          </span>
        </dd>
        <template v-if="reserve">
          <dt>Reservequelle</dt>
          <dd>
            <StatusIcon :state="reserve.state" :label="live.on_air === 'reserve' ? 'auf Sendung' : reserve.label" show-label data-testid="live-reserve" />
            <span v-if="reserve.state !== 'ok' && live.on_air === 'main'" class="rp-hint"> · Fällt die Zuspielung jetzt aus, {{ station.fallback ? 'läuft das Ersatzprogramm' : 'hören die Hörer Stille' }}.</span>
          </dd>
        </template>
        <dt>Encoder</dt>
        <dd>
          <StatusIcon :state="encoder.state" :label="encoder.label" show-label data-testid="live-encoder" />
          <span v-if="live.encoder_restarts > 0" class="rp-hint"> · {{ live.encoder_restarts }} Neustarts seit dem Start des Agents</span>
        </dd>
        <template v-if="(live.stream_errors ?? 0) > 0">
          <dt>Störungen der Quelle</dt>
          <dd>
            <StatusIcon state="warn" :label="streamErrorLabel" show-label data-testid="live-stream-errors" />
            <span class="rp-hint"> · Der Encoder startet nach jeder Störung neu. Häufen sie sich, prüfe die Einstellungen des Sendeprogramms.</span>
          </dd>
        </template>
        <template v-if="(live.rejected_logins ?? 0) > 0">
          <dt>Abgelehnte Anmeldungen</dt>
          <dd>
            <StatusIcon state="warn" :label="rejectedLabel" show-label data-testid="live-rejected-logins" />
            <span class="rp-hint"> · Stimmt das Passwort im Sendeprogramm? Kennst du die Adresse nicht, versucht sich jemand Fremdes anzumelden.</span>
          </dd>
        </template>
        <dt>Format der Zuspielung</dt>
        <dd>{{ live.detected_format ?? 'noch nicht erkannt' }}</dd>
        <dt>Aktueller Titel</dt>
        <dd v-if="live.current_title" class="rp-playing" data-testid="live-title">
          <CoverThumb :url="live.current_cover_url" size="large" /><span class="rp-title">{{ live.current_title }}</span>
        </dd>
        <dd v-else>kein Titel gemeldet</dd>
        <dt>Stand</dt>
        <dd>{{ age === null ? 'Icecast hat noch nicht geantwortet' : ageText(age) }}</dd>
      </dl>
    </template>
  </div>
</template>
