<script setup lang="ts">
import { ref } from 'vue'
import { FileAudio, Trash2, Upload } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { formatDateTime } from '@/format'
import { useForm } from '@/lib/useForm'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const input = ref<HTMLInputElement | null>(null)
const message = ref<string | null>(null)
const { busy, error, run } = useForm()

async function upload(): Promise<void> {
  const file = input.value?.files?.[0]
  if (!file) return
  message.value = null
  const data = new FormData()
  data.append('file', file)
  const result = await run(() => api<{ message: string }>('POST', `/api/stations/${props.station.slug}/fallback`, data, { timeoutMs: 300_000 }))
  if (input.value) input.value.value = ''
  if (!result) return
  message.value = result.message
  emit('changed')
}

async function remove(): Promise<void> {
  if (!window.confirm('Ersatzdatei entfernen? Fällt die Quelle aus, hören die Leute dann Stille.')) return
  const result = await run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/fallback`))
  if (!result) return
  message.value = result.message
  emit('changed')
}
</script>

<template>
  <section class="rp-stack" aria-labelledby="fallback-title">
    <h3 id="fallback-title" style="margin: 0">Ersatzdatei</h3>
    <p class="rp-hint">Läuft, wenn das Sendeprogramm getrennt ist oder nur Stille sendet, etwa eine Schleife mit Senderkennung und Musik.</p>
    <ErrorAlert :message="error" />
    <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>
    <p v-if="station.fallback" class="rp-file">
      <FileAudio aria-hidden="true" />
      <span><strong>{{ station.fallback.name }}</strong><br /><span class="rp-hint">hochgeladen {{ formatDateTime(station.fallback.updated_at) }}</span></span>
    </p>
    <p v-else class="rp-hint">Noch keine Ersatzdatei. Bei einem Ausfall läuft Stille.</p>
    <div v-if="manage" class="rp-actions">
      <label class="bc-button bc-button--secondary rp-upload" :aria-disabled="busy">
        <Upload aria-hidden="true" /> {{ station.fallback ? 'Andere Datei hochladen' : 'Datei hochladen' }}
        <input ref="input" class="bc-sr" type="file" accept="audio/*,.mp3,.aac,.m4a,.wav,.flac,.ogg" :disabled="busy" @change="upload" />
      </label>
      <button v-if="station.fallback" class="bc-button bc-button--icon" type="button" title="Ersatzdatei entfernen" :disabled="busy" @click="remove">
        <Trash2 aria-hidden="true" /><span class="bc-sr">Ersatzdatei entfernen</span>
      </button>
    </div>
    <p v-if="busy" class="rp-loading" role="status">Die Datei wird hochgeladen und umgewandelt …</p>
  </section>
</template>
