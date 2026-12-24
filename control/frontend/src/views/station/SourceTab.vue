<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { onMounted, ref } from 'vue'
import CopyField from '@/components/CopyField.vue'
import FallbackCard from './FallbackCard.vue'
import ReserveCard from './ReserveCard.vue'
import SourceGuide from './SourceGuide.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import { restartLines, stationListeners } from '@/lib/impact'
import type { Connection, StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const connection = ref<Connection | null>(null)
const connectionError = ref<string | null>(null)
const form = ref({
  source_mode: props.station.source_mode,
  source_protocol: props.station.source_protocol,
  pull_url: props.station.pull_url ?? '',
  source_codec: props.station.source_codec,
  source_bitrate: props.station.source_bitrate,
})
const saved = ref<string | null>(null)
const { busy, error, fields, run } = useForm()

async function loadConnection(): Promise<void> {
  if (!props.manage) return
  try {
    connection.value = await api<Connection>('GET', `/api/stations/${props.station.slug}/connection`)
  } catch (e) {
    connectionError.value = errorMessage(e)
  }
}

/** Ändert das Speichern etwas, das der Encoder übernehmen muss? */
function changesEncoder(): boolean {
  const s = props.station
  const f = form.value

  return f.source_mode !== s.source_mode
    || f.source_protocol !== s.source_protocol
    || (f.source_mode === 'pull' && f.pull_url !== (s.pull_url ?? ''))
    || f.source_codec !== s.source_codec
    || f.source_bitrate !== s.source_bitrate
}

async function save(): Promise<void> {
  saved.value = null
  if (changesEncoder()) {
    const { total } = await stationListeners(props.station.slug)
    const ok = await confirmAction({ title: 'Zuspielung ändern?', lines: restartLines(props.station.name, total), confirmLabel: 'Zuspielung ändern' })
    if (!ok) return
  }
  const body = { ...form.value, pull_url: form.value.source_mode === 'pull' ? form.value.pull_url : null }
  const result = await run(() => api('PATCH', `/api/stations/${props.station.slug}`, body))
  if (result === undefined) return
  saved.value = 'Die Zuspielung ist gespeichert. Der Encoder übernimmt sie beim nächsten Abgleich.'
  emit('changed')
  await loadConnection()
}

async function newPassword(): Promise<void> {
  const { total } = await stationListeners(props.station.slug)
  const ok = await confirmAction({
    title: 'Neues Passwort erzeugen?',
    lines: ['Das Sendeprogramm wird getrennt und verbindet sich erst wieder, wenn du dort das neue Passwort einträgst. Bis dahin läuft '
      + (props.station.reserve_mode && props.station.reserve_mode !== 'off' ? 'die Reservequelle, ohne sie ' : '') + 'das Ersatzprogramm oder Stille.', ...restartLines(props.station.name, total)],
    confirmLabel: 'Neues Passwort erzeugen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await run(() => api<{ password: string; message: string }>('POST', `/api/stations/${props.station.slug}/source-password`))
  if (!result) return
  saved.value = result.message
  await loadConnection()
}

/** Erlaubt oder sperrt die Zuspielung ohne TLS für diesen Sender; die Adresse erscheint erst mit Erlaubnis. */
async function togglePlain(allowed: boolean): Promise<void> {
  const result = await run(() => api<unknown>('PATCH', `/api/stations/${props.station.slug}`, { ingest_plain_allowed: allowed }))
  if (result === undefined) {
    await loadConnection()
    return
  }
  if (connection.value) connection.value = { ...connection.value, ingest_plain_allowed: allowed }
  await loadConnection()
  emit('changed')
}

/** Mit der Reservequelle kommen ihre Zugangsdaten dazu oder fallen weg. */
async function reserveChanged(): Promise<void> {
  emit('changed')
  await loadConnection()
}

onMounted(loadConnection)
</script>

<template>
  <div class="bc-panel__body">
    <ErrorAlert :message="error" />
    <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p class="bc-alert__title">Übernommen</p><p>{{ saved }}</p></div>
    <div v-if="station.source_format_mismatch" class="bc-alert bc-alert--warn" role="status" data-testid="source-mismatch">
      <p class="bc-alert__title">Die Zuspielung kommt in einem anderen Format</p>
      <p>Eingestellt ist {{ station.source_codec.toUpperCase() }} mit {{ station.source_bitrate }} kbps, ankommt {{ station.detected_format }}. Der MP3-Stream wird deshalb neu codiert. {{ station.source_mode === 'pull' ? 'Passe die Angabe unten an.' : 'Passe die Angabe unten an oder stell das Sendeprogramm um.' }}</p>
    </div>

    <div class="rp-grid-2">
      <form class="rp-stack" @submit.prevent="save">
        <h3 style="margin: 0">So kommt dein Programm zur Plattform</h3>
        <div>
          <label for="source-mode">Art der Zuspielung</label>
          <select id="source-mode" v-model="form.source_mode" class="bc-select" :disabled="!manage">
            <option value="push">Mein Sendeprogramm sendet zur Plattform</option>
            <option value="pull">Die Plattform holt einen laufenden Stream ab</option>
          </select>
        </div>
        <div v-if="form.source_mode === 'push'">
          <label for="source-protocol">Protokoll des Sendeprogramms</label>
          <select id="source-protocol" v-model="form.source_protocol" class="bc-select" :disabled="!manage">
            <option value="icecast">Icecast (Einhängepunkt /live, Benutzer source)</option>
            <option value="shoutcast">Shoutcast v1 (nur Passwort, Port + 1)</option>
          </select>
        </div>
        <div v-else>
          <label for="source-url">Adresse des Streams</label>
          <input id="source-url" v-model="form.pull_url" class="bc-input rp-mono" type="url" placeholder="https://…" :disabled="!manage" :aria-invalid="!!fields.pull_url" :aria-describedby="describedBy(fields.pull_url, 'source-url')" />
          <FieldError for-id="source-url" :message="fields.pull_url" />
        </div>
        <div class="rp-grid-2">
          <div>
            <label for="source-codec">Format der Zuspielung</label>
            <select id="source-codec" v-model="form.source_codec" class="bc-select" :disabled="!manage">
              <option value="mp3">MP3</option>
              <option value="aac">AAC</option>
            </select>
          </div>
          <div>
            <label for="source-bitrate">Bitrate der Zuspielung</label>
            <div class="bc-addon"><input id="source-bitrate" v-model.number="form.source_bitrate" class="bc-input" type="number" min="16" max="512" :disabled="!manage" :aria-invalid="!!fields.source_bitrate" :aria-describedby="describedBy(fields.source_bitrate, 'source-bitrate')" /><span>kbps</span></div>
            <FieldError for-id="source-bitrate" :message="fields.source_bitrate" />
          </div>
        </div>
        <p class="rp-hint">Kommt die Zuspielung als MP3 in der Bitrate des MP3-Streams, gibt die Plattform sie unverändert an die Hörer weiter.</p>
        <div v-if="manage" class="rp-actions"><button class="bc-button" type="submit" :disabled="busy">Zuspielung speichern</button></div>
      </form>

      <div v-if="manage && form.source_mode === 'push'">
        <h3 style="margin-top: 0">Diese Daten trägst du im Sendeprogramm ein</h3>
        <ErrorAlert :message="connectionError" />
        <template v-if="connection">
          <div v-if="connection.protocol === 'shoutcast' && !connection.direct" class="bc-alert bc-alert--warn" role="status" data-testid="shoutcast-ingest-off">
            Shoutcast-v1-Sendeprogramme können sich auf dieser Plattform nicht verbinden, weil ihre Ports nicht offen sind.
            Stell das Sendeprogramm auf Icecast um und nimm die Adresse unten, oder bitte den Betreiber, ENCODER_PORTS_PUBLIC
            einzuschalten.
          </div>
        </template>
        <dl v-if="connection" class="rp-facts" data-testid="ingest">
          <template v-if="connection.protocol === 'shoutcast' && connection.direct">
            <dt>Server</dt><dd><CopyField :value="connection.direct.host" label="Server" /></dd>
            <dt>Port</dt>
            <dd>
              <CopyField :value="String(connection.direct.shoutcast_port)" label="Port" />
              <p class="rp-hint">Shoutcast v1 sendet auf Port {{ connection.direct.shoutcast_port }}, ohne Verschlüsselung.</p>
            </dd>
          </template>
          <template v-else>
            <dt>Server</dt><dd><CopyField :value="connection.ingest.host" label="Server" /></dd>
            <dt>Port</dt>
            <dd>
              <CopyField :value="String(connection.ingest.port)" label="Port" />
              <p class="rp-hint">Mit Verschlüsselung: Schalte im Sendeprogramm TLS oder SSL ein.</p>
            </dd>
          </template>
          <template v-if="connection.protocol === 'icecast'">
            <dt>Einhängepunkt (Mount)</dt><dd><CopyField :value="connection.mount" label="Einhängepunkt" /></dd>
            <dt>Benutzer</dt><dd><CopyField :value="connection.user" label="Benutzer" /></dd>
          </template>
          <dt>Passwort</dt>
          <dd>
            <CopyField :value="connection.password" label="Passwort" secret />
            <button class="bc-button bc-button--secondary" type="button" style="margin-top: 8px" :disabled="busy" @click="newPassword">Neues Passwort erzeugen</button>
          </dd>
        </dl>
        <details v-if="connection && connection.protocol === 'icecast' && (connection.ingest_plain_available || connection.ingest_legacy || connection.direct)" class="rp-guide" data-testid="ingest-legacy">
          <summary>Sendeprogramm ohne Verschlüsselung</summary>
          <p class="rp-hint" style="margin: 12px 0 0">
            Ältere Sendeprogramme können kein TLS. Sie nehmen diese Adresse; Passwort, Mount und Benutzer bleiben gleich. Das
            Passwort geht dabei unverschlüsselt über die Leitung, nimm deshalb die Adresse oben, wann immer es geht.
          </p>
          <template v-if="connection.ingest_plain_available">
            <label v-if="manage" class="rp-actions" data-testid="ingest-plain-switch" style="margin-top: 12px">
              <input type="checkbox" :checked="connection.ingest_plain_allowed" :disabled="busy" @change="togglePlain(($event.target as HTMLInputElement).checked)" />
              Zuspielung ohne TLS erlauben
            </label>
            <p v-if="!connection.ingest_plain_allowed" class="rp-hint">Solange der Schalter aus ist, nimmt die Plattform dieses Sendeprogramm nur mit TLS an.</p>
          </template>
          <dl class="rp-facts" style="padding-top: 8px">
            <template v-if="connection.ingest_legacy">
              <dt>Server</dt><dd><CopyField :value="connection.ingest_legacy.host" label="Server ohne Verschlüsselung" /></dd>
              <dt>Port</dt><dd><CopyField :value="String(connection.ingest_legacy.port)" label="Port ohne Verschlüsselung" /></dd>
            </template>
            <template v-if="connection.direct">
              <dt>Direkter Port</dt>
              <dd>
                <CopyField :value="`${connection.direct.host}:${connection.direct.port}`" label="Server und direkter Port" />
                <p class="rp-hint">Bisherige Adresse des Senders, gilt weiter.</p>
              </dd>
            </template>
          </dl>
        </details>
        <p v-else-if="!connection && !connectionError" class="rp-loading">Lade Zugangsdaten …</p>
        <SourceGuide v-if="connection" :connection="connection" />
      </div>
    </div>

    <hr class="rp-rule" />
    <ReserveCard :station="station" :manage="manage" :connection="connection" @changed="reserveChanged" />

    <hr class="rp-rule" />
    <FallbackCard :station="station" :manage="manage" @changed="emit('changed')" />
  </div>
</template>
