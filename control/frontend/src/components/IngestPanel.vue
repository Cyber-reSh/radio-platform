<script setup lang="ts">
import { ref } from 'vue'
import { api, errorMessage } from '@/api'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import type { OverviewResponse } from '@/types'

/** Weg der Hörerdaten in die Statistik, nur für Betreiber. */
defineProps<{ ingest: NonNullable<OverviewResponse['ingest']> }>()

const busy = ref(false)
const error = ref('')
const queued = ref<number | null>(null)

const time = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

function receivedText(value: string | null): string {
  return value === null ? 'noch nie' : `${time.format(new Date(value))} Uhr`
}

function queuedText(count: number): string {
  if (count === 0) return 'Es wartet keine Lieferung mehr. Die Anzeige zieht gleich nach.'

  return count === 1 ? '1 Lieferung wartet jetzt auf ihre Verarbeitung.' : `${count} Lieferungen warten jetzt auf ihre Verarbeitung.`
}

async function retry(): Promise<void> {
  busy.value = true
  error.value = ''
  queued.value = null
  try {
    queued.value = (await api<{ queued: number }>('POST', '/api/stats/ingest/retry')).queued
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="bc-panel" data-testid="overview-ingest">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Hörerdaten für die Statistik</h2>
      <StatusIcon :state="ingest.state" :label="ingest.label" show-label />
    </div>
    <p class="bc-panel__body rp-overview-text">{{ ingest.message }}</p>
    <ErrorAlert title="Der neue Versuch ist nicht gestartet" :message="error" />
    <p v-if="queued !== null" class="rp-overview-text" role="status">{{ queuedText(queued) }}</p>
    <p v-if="ingest.retryable > 0" class="rp-overview-text">
      <button type="button" class="bc-button" :disabled="busy" @click="retry">{{ busy ? 'Starte …' : 'Erneut verarbeiten' }}</button>
    </p>
    <div v-if="ingest.nodes.length > 0" class="bc-table-wrap">
      <table class="bc-table">
        <thead>
          <tr><th>Knoten</th><th class="bc-hide-narrow">Letzter Empfang</th></tr>
        </thead>
        <tbody>
          <tr v-for="node in ingest.nodes" :key="node.name" data-testid="ingest-node">
            <td>
              <span class="bc-row-title">{{ node.name }}</span>
              <span class="bc-row-sub bc-only-narrow">{{ receivedText(node.last_received_at) }}</span>
            </td>
            <td class="bc-hide-narrow">{{ receivedText(node.last_received_at) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
