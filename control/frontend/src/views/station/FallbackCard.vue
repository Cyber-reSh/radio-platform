<script setup lang="ts">
import { computed, ref } from 'vue'
import { FileAudio, Trash2, Upload } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, uploadTimeout } from '@/api'
import { formatDateTime } from '@/format'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const input = ref<HTMLInputElement | null>(null)
const message = ref<string | null>(null)
const { busy, error, run } = useForm()
/** Mit Reservequelle kommt das Ersatzprogramm erst nach ihr. */
const reserve = computed(() => (props.station.reserve_mode ?? 'off') !== 'off')
/** Was gerade läuft; der Hinweis unter den Knöpfen nennt es. */
const activity = ref<'upload' | 'remove' | null>(null)

async function upload(): Promise<void> {
  const file = input.value?.files?.[0]
  if (!file) return
  message.value = null
  const data = new FormData()
  data.append('file', file)
  activity.value = 'upload'
  const result = await run(() => api<{ message: string }>('POST', `/api/stations/${props.station.slug}/fallback`, data, { timeoutMs: uploadTimeout() }))
  activity.value = null
  if (input.value) input.value.value = ''
  if (!result) return
  message.value = result.message
  emit('changed')
}

async function remove(): Promise<void> {
  const ok = await confirmAction({
    title: 'Ersatzprogramm entfernen?',
    lines: [`${reserve.value ? 'Fallen Zuspielung und Reservequelle danach zugleich' : 'Fällt die Zuspielung danach'} aus, hören die Hörer Stille, bis wieder ein Programm ankommt.`],
    confirmLabel: 'Ersatzprogramm entfernen',
    tone: 'danger',
  })
  if (!ok) return
  activity.value = 'remove'
  const result = await run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/fallback`))
  activity.value = null
  if (!result) return
  message.value = result.message
  emit('changed')
}
</script>

<template>
  <section class="rp-stack" aria-labelledby="fallback-title">
    <h3 id="fallback-title" class="rp-section-title">Ersatzprogramm bei Ausfall</h3>
    <p class="rp-hint">Läuft, wenn das Sendeprogramm getrennt ist oder nur Stille sendet{{ reserve ? ' und auch die Reservequelle fehlt' : '' }}, etwa eine Schleife mit Senderkennung und Musik.</p>
    <ErrorAlert :message="error" />
    <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>
    <p v-if="station.fallback" class="rp-file">
      <FileAudio aria-hidden="true" />
      <span><strong>{{ station.fallback.name }}</strong><br /><span class="rp-hint">hochgeladen {{ formatDateTime(station.fallback.updated_at) }}</span></span>
    </p>
    <p v-else class="rp-hint">Noch kein Ersatzprogramm. {{ reserve ? 'Fällt auch die Reservequelle aus, hören die Hörer Stille.' : 'Bei einem Ausfall hören die Hörer Stille.' }}</p>
    <div v-if="manage" class="rp-actions">
      <label class="bc-button bc-button--secondary rp-upload" :aria-disabled="busy">
        <Upload aria-hidden="true" /> {{ station.fallback ? 'Andere Datei hochladen' : 'Datei hochladen' }}
        <input ref="input" class="bc-sr" type="file" accept="audio/*,.mp3,.aac,.m4a,.wav,.flac,.ogg" :disabled="busy" @change="upload" />
      </label>
      <button v-if="station.fallback" class="bc-button bc-button--icon" type="button" title="Ersatzprogramm entfernen" :disabled="busy" @click="remove">
        <Trash2 aria-hidden="true" /><span class="bc-sr">Ersatzprogramm entfernen</span>
      </button>
    </div>
    <p v-if="busy && activity" class="rp-loading" role="status">{{ activity === 'upload' ? 'Die Datei wird hochgeladen und umgewandelt …' : 'Das Ersatzprogramm wird entfernt …' }}</p>
  </section>
</template>
