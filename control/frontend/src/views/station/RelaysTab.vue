<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { onMounted, ref } from 'vue'
import { Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import { restartLines, stationListeners } from '@/lib/impact'
import type { RelayOutput, StationDetail, StationStream } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const relays = ref<RelayOutput[] | null>(null)
const streams = ref<StationStream[]>([])
const loadError = ref<string | null>(null)
const message = ref<string | null>(null)
const empty = () => ({ stream: '', protocol: 'icecast' as 'icecast' | 'shoutcast', host: '', port: 8000, mount: '/live', username: 'source', password: '', label: '' })
const form = ref(empty())
const { busy, error, fields, run } = useForm()
const rowAction = useForm()

async function load(): Promise<void> {
  loadError.value = null
  try {
    const [r, s] = await Promise.all([
      api<{ relays: RelayOutput[] }>('GET', `/api/stations/${props.station.slug}/relays`),
      api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`),
    ])
    relays.value = r.relays
    streams.value = s.streams
    if (form.value.stream === '' && s.streams[0]) form.value.stream = s.streams[0].template
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

function streamName(slug: string): string {
  return streams.value.find((s) => s.template === slug)?.name ?? slug
}

async function create(): Promise<void> {
  message.value = null
  const body = { ...form.value, mount: form.value.protocol === 'icecast' ? form.value.mount : null, username: form.value.protocol === 'icecast' ? form.value.username : null }
  const result = await run(() => api<RelayOutput>('POST', `/api/stations/${props.station.slug}/relays`, body))
  if (!result) return
  message.value = `${result.host}:${result.port} ist eingetragen. Die Plattform sendet ab dem nächsten Abgleich dorthin.`
  form.value = { ...empty(), stream: form.value.stream }
  await load()
}

async function toggle(relay: RelayOutput, enabled: boolean): Promise<void> {
  const { total } = await stationListeners(props.station.slug)
  const ok = await confirmAction({
    title: enabled ? `Wieder an ${relay.host} senden?` : `Senden an ${relay.host} anhalten?`,
    lines: [
      enabled ? `${relay.host}:${relay.port} bekommt den Stream ${streamName(relay.stream)} wieder.` : `${relay.host}:${relay.port} bekommt den Stream danach nicht mehr.`,
      ...restartLines(props.station.name, total),
    ],
    confirmLabel: enabled ? 'Einschalten' : 'Abschalten',
    tone: enabled ? 'default' : 'danger',
  })
  if (!ok) return
  const result = await rowAction.run(() => api<RelayOutput>('PATCH', `/api/stations/${props.station.slug}/relays/${relay.id}`, { enabled }))
  if (result) Object.assign(relay, result)
}

async function remove(relay: RelayOutput): Promise<void> {
  const { total } = await stationListeners(props.station.slug)
  const ok = await confirmAction({
    title: `${relay.host} entfernen?`,
    lines: [`${relay.host}:${relay.port} bekommt den Stream danach nicht mehr.`, ...(relay.enabled ? restartLines(props.station.name, total) : [])],
    confirmLabel: 'Server entfernen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await rowAction.run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/relays/${relay.id}`))
  if (!result) return
  message.value = result.message
  await load()
}

onMounted(load)
</script>

<template>
  <section class="bc-panel__body rp-stack" aria-labelledby="relays-title">
    <h3 id="relays-title" class="rp-section-title">An fremde Server senden</h3>
    <p class="rp-hint">Die Plattform kann einen Stream zusätzlich an fremde Server schicken, etwa an einen bestehenden Shoutcast-Server eines Partners.</p>
    <ErrorAlert :message="loadError" />
    <ErrorAlert title="Nicht geändert" :message="rowAction.error.value" />
    <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>

    <p v-if="!relays && !loadError" class="rp-loading" role="status">Lade die fremden Server …</p>
    <table v-else-if="relays?.length" class="bc-table">
      <thead>
        <tr><th>Ziel</th><th class="bc-hide-narrow">Stream</th><th class="bc-hide-narrow">Protokoll</th><th>Aktiv</th><th><span class="bc-sr">Aktionen</span></th></tr>
      </thead>
      <tbody>
        <tr v-for="relay in relays" :key="relay.id">
          <td>
            <span class="bc-row-title">{{ relay.label ?? relay.host }}</span>
            <span class="bc-row-sub"><span class="rp-mono">{{ relay.host }}:{{ relay.port }}{{ relay.mount ?? '' }}</span><span class="bc-only-narrow"> · {{ streamName(relay.stream) }} · {{ relay.protocol === 'shoutcast' ? 'Shoutcast' : 'Icecast' }}</span></span>
          </td>
          <td class="bc-hide-narrow">{{ streamName(relay.stream) }}</td>
          <td class="bc-hide-narrow">{{ relay.protocol === 'shoutcast' ? 'Shoutcast' : 'Icecast' }}</td>
          <td><SwitchField :model-value="relay.enabled" :label="`An ${relay.host} senden`" :disabled="!manage || rowAction.busy.value" @update:model-value="(value: boolean) => toggle(relay, value)" /></td>
          <td>
            <button v-if="manage" class="bc-button bc-button--icon" type="button" :title="`${relay.host} entfernen`" :disabled="rowAction.busy.value" @click="remove(relay)">
              <Trash2 aria-hidden="true" /><span class="bc-sr">{{ relay.host }} entfernen</span>
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="relays" class="rp-hint">Noch kein fremder Server eingetragen.{{ manage ? ' Unten trägst du den ersten ein.' : '' }}</p>

    <form v-if="manage" class="rp-stack" @submit.prevent="create">
      <h4 class="rp-subtitle">Fremden Server hinzufügen</h4>
      <ErrorAlert title="Server nicht hinzugefügt" :message="error" />
      <div class="rp-grid-2">
        <div>
          <label for="relay-stream">Stream</label>
          <select id="relay-stream" v-model="form.stream" class="bc-select" :aria-invalid="!!fields.stream" :aria-describedby="describedBy(fields.stream, 'relay-stream')">
            <option v-for="s in streams" :key="s.template" :value="s.template">{{ s.name }}</option>
          </select>
        </div>
        <div>
          <label for="relay-protocol">Protokoll des Zielservers</label>
          <select id="relay-protocol" v-model="form.protocol" class="bc-select">
            <option value="icecast">Icecast</option>
            <option value="shoutcast">Shoutcast v1</option>
          </select>
        </div>
        <div>
          <label for="relay-host">Server</label>
          <input id="relay-host" v-model="form.host" class="bc-input rp-mono" required placeholder="stream.example.org" :aria-invalid="!!fields.host" :aria-describedby="describedBy(fields.host, 'relay-host')" />
          <FieldError for-id="relay-host" :message="fields.host" />
        </div>
        <div>
          <label for="relay-port">Port</label>
          <input id="relay-port" v-model.number="form.port" class="bc-input" type="number" min="1" max="65535" required :aria-invalid="!!fields.port" :aria-describedby="describedBy(fields.port, 'relay-port')" />
          <FieldError for-id="relay-port" :message="fields.port" />
        </div>
        <template v-if="form.protocol === 'icecast'">
          <div>
            <label for="relay-mount">Einhängepunkt (Mount)</label>
            <input id="relay-mount" v-model="form.mount" class="bc-input rp-mono" required :aria-invalid="!!fields.mount" :aria-describedby="describedBy(fields.mount, 'relay-mount')" />
            <FieldError for-id="relay-mount" :message="fields.mount" />
          </div>
          <div>
            <label for="relay-user">Benutzer</label>
            <input id="relay-user" v-model="form.username" class="bc-input rp-mono" />
          </div>
        </template>
        <div>
          <label for="relay-password">Passwort des Zielservers</label>
          <input id="relay-password" v-model="form.password" class="bc-input" type="password" autocomplete="new-password" required :aria-invalid="!!fields.password" :aria-describedby="describedBy(fields.password, 'relay-password')" />
          <FieldError for-id="relay-password" :message="fields.password" />
        </div>
        <div>
          <label for="relay-label">Bezeichnung (optional)</label>
          <input id="relay-label" v-model="form.label" class="bc-input" maxlength="120" placeholder="z. B. Partnersender" />
        </div>
      </div>
      <div class="rp-actions"><button class="bc-button" type="submit" :disabled="busy">Server hinzufügen</button></div>
    </form>
  </section>
</template>
