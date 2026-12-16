<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/api'
import { RETRY_SECONDS } from '@/lib/polling'
import { formatLevel, levelPercent, METER_WARMUP_SECONDS, type LevelMeter, type ProcessedMeter, type SoundMeters } from '@/lib/sound'

const props = defineProps<{ slug: string; intervalMs: number }>()
const meters = ref<SoundMeters | null>(null)
const error = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
let stopped = false

// Messwerte holt die Seite nur, solange der Reiter offen und sichtbar ist: Im Encoder misst dann nichts unnötig mit.
async function tick(): Promise<void> {
  if (stopped) return
  if (document.visibilityState === 'visible') {
    try {
      meters.value = (await api<{ meters: SoundMeters }>('GET', `/api/stations/${props.slug}/sound/meters`)).meters
      error.value = ''
    } catch (e) {
      meters.value = null
      error.value = errorMessage(e)
    }
  }
  // Antwortet der Encoder nicht, fragt die Seite seltener nach, bis er wieder da ist.
  if (!stopped) timer = setTimeout(() => void tick(), error.value ? Math.max(props.intervalMs, RETRY_SECONDS * 1000) : props.intervalMs)
}

function onVisible(): void {
  if (document.visibilityState === 'visible') {
    clearTimeout(timer)
    void tick()
  }
}

onMounted(() => {
  document.addEventListener('visibilitychange', onVisible)
  void tick()
})
onBeforeUnmount(() => {
  stopped = true
  clearTimeout(timer)
  document.removeEventListener('visibilitychange', onVisible)
})

const warming = computed(() => meters.value !== null && meters.value.measuring_seconds < METER_WARMUP_SECONDS)

interface Column { key: string; title: string; meter: LevelMeter | ProcessedMeter | null; note: string | null }
const columns = computed<Column[]>(() => {
  const m = meters.value
  if (!m) return []
  const air = m.air.agc_gain === null && m.air.limiter_gain === null && (m.air.processed === 0 || m.air.processed === false)
  return [
    { key: 'input', title: 'Eingang', meter: m.input, note: null },
    { key: 'air', title: 'Auf Sendung', meter: m.air, note: air ? 'Bearbeitung aus: gleich dem Eingang' : null },
    { key: 'preview', title: 'Vorhören', meter: m.preview.active ? m.preview : null, note: m.preview.active ? null : 'läuft nicht' },
  ]
})

function gain(meter: LevelMeter | ProcessedMeter | null, key: 'agc_gain' | 'limiter_gain'): string | null {
  if (!meter || !(key in meter)) return null
  return formatLevel((meter as ProcessedMeter)[key], 'dB')
}
</script>

<template>
  <section class="rp-sound-meters" aria-labelledby="sound-meters-title">
    <h3 id="sound-meters-title" class="rp-subtitle">Pegel</h3>
    <p v-if="error" class="rp-hint" role="status" data-testid="meters-error">Keine Messwerte: {{ error }}</p>
    <p v-else-if="!meters" class="rp-loading" role="status">Lade die Messwerte …</p>
    <template v-else>
      <p v-if="warming" class="rp-hint" role="status" data-testid="meters-warming">Die Messung läuft gerade an. Die Werte sind in wenigen Sekunden verlässlich.</p>
      <div class="rp-sound-meters__grid">
        <div v-for="column in columns" :key="column.key" class="rp-meter" :data-testid="`meter-${column.key}`">
          <p class="rp-meter__title">{{ column.title }}</p>
          <template v-if="column.meter">
            <div class="rp-meter__bar" role="meter" :aria-valuenow="column.meter.short ?? undefined" aria-valuemin="-60" aria-valuemax="0" :aria-label="`Kurzzeit-Lautheit ${column.title}`">
              <span :style="{ width: `${levelPercent(column.meter.short)}%` }"></span>
            </div>
            <dl class="rp-meter__values">
              <dt>Kurzzeit</dt><dd class="rp-mono">{{ formatLevel(column.meter.short) }}</dd>
              <dt>Momentan</dt><dd class="rp-mono">{{ formatLevel(column.meter.momentary) }}</dd>
              <dt>Spitze</dt><dd class="rp-mono">{{ formatLevel(column.meter.peak, 'dB') }}</dd>
              <template v-if="gain(column.meter, 'agc_gain') !== null">
                <dt>Regelverstärker</dt><dd class="rp-mono">{{ gain(column.meter, 'agc_gain') }}</dd>
                <dt>Begrenzer</dt><dd class="rp-mono">{{ gain(column.meter, 'limiter_gain') }}</dd>
              </template>
            </dl>
          </template>
          <p v-if="column.note" class="rp-hint">{{ column.note }}</p>
        </div>
      </div>
    </template>
  </section>
</template>
