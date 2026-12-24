<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { BellRing, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { useForm } from '@/lib/useForm'
import type { AlertChannel, AlertChannelType, State, StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()

const TYPES: Record<AlertChannelType, string> = { ntfy: 'ntfy', telegram: 'Telegram', webhook: 'Webhook' }

const channels = ref<AlertChannel[] | null>(null)
const ntfyServer = ref('')
const loadError = ref<string | null>(null)
const message = ref<string | null>(null)
const type = ref<AlertChannelType>('ntfy')
const form = ref(empty())
const { busy, error, fields, run } = useForm()
const rowAction = useForm()
const base = computed(() => `/api/stations/${props.station.slug}/alert-channels`)

/** Wer das Thema kennt, liest bei ntfy mit. Der Vorschlag endet deshalb auf zwölf zufällige Zeichen. */
function randomTopic(): string {
  const alphabet = 'abcdefghijkmnpqrstuvwxyz23456789'
  const random = [...crypto.getRandomValues(new Uint8Array(12))].map((n) => alphabet[n % alphabet.length]).join('')
  return `radio-${props.station.slug}-${random}`
}

function empty() {
  return { label: '', topic: randomTopic(), server: ntfyServer.value, token: '', bot_token: '', chat_id: '', url: '', secret: '' }
}

function body(): Record<string, string> {
  const { label, topic, server, token, bot_token, chat_id, url, secret } = form.value
  const byType: Record<AlertChannelType, Record<string, string>> = { ntfy: { server, topic, token }, telegram: { bot_token, chat_id }, webhook: { url, secret } }
  return { type: type.value, label, ...byType[type.value] }
}

function name(channel: AlertChannel): string {
  return channel.label ?? channel.target
}

function state(channel: AlertChannel): { state: State; label: string } {
  if (!channel.enabled) return { state: 'off', label: 'Ausgeschaltet' }
  if (channel.last_error) return { state: 'error', label: `Zuletzt nicht angekommen am ${formatDateTime(channel.last_failed_at)}` }
  if (channel.last_delivered_at) return { state: 'ok', label: `Zuletzt angekommen am ${formatDateTime(channel.last_delivered_at)}` }
  return { state: 'warn', label: 'Noch nicht getestet' }
}

async function load(): Promise<void> {
  loadError.value = null
  try {
    const result = await api<{ channels: AlertChannel[]; ntfy_server: string }>('GET', base.value)
    channels.value = result.channels
    if (form.value.server === '') form.value.server = result.ntfy_server
    ntfyServer.value = result.ntfy_server
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function create(): Promise<void> {
  message.value = null
  const result = await run(() => api<AlertChannel>('POST', base.value, body()))
  if (!result) return
  message.value = result.type === 'ntfy'
    ? `Kanal angelegt. Abonniere jetzt in der ntfy-App das Thema ${result.target} und schick danach mit der Glocke einen Testalarm.`
    : 'Kanal angelegt. Schick jetzt mit der Glocke einen Testalarm.'
  form.value = empty()
  await load()
}

async function test(channel: AlertChannel): Promise<void> {
  message.value = null
  const result = await rowAction.run(() => api<{ message: string }>('POST', `${base.value}/${channel.id}/test`))
  if (result) message.value = result.message
  await load()
}

async function toggle(channel: AlertChannel, enabled: boolean): Promise<void> {
  message.value = null
  const result = await rowAction.run(() => api<AlertChannel>('PATCH', `${base.value}/${channel.id}`, { enabled }))
  if (result) Object.assign(channel, result)
}

async function remove(channel: AlertChannel): Promise<void> {
  message.value = null
  const ok = await confirmAction({
    title: `${name(channel)} entfernen?`,
    lines: ['Alarme kommen danach über diesen Kanal nicht mehr an. Zum Wiedereinrichten brauchst du die Zugangsdaten erneut.'],
    confirmLabel: 'Kanal entfernen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await rowAction.run(() => api<{ message: string }>('DELETE', `${base.value}/${channel.id}`))
  if (!result) return
  message.value = result.message
  await load()
}

onMounted(load)
</script>

<template>
  <section class="bc-panel__body rp-stack" aria-labelledby="channels-title">
    <h3 id="channels-title" class="rp-section-title">Alarme aufs Handy</h3>
    <p class="rp-hint">Jeder Alarm und jede Entwarnung geht zusätzlich zur E-Mail über diese Kanäle raus. Fällt einer aus, kommen die anderen trotzdem an.</p>
    <ErrorAlert :message="loadError" />
    <ErrorAlert title="Das hat nicht geklappt" :message="rowAction.error.value" />
    <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>

    <p v-if="!channels && !loadError" class="rp-loading">Lade die Kanäle …</p>
    <table v-else-if="channels?.length" class="bc-table rp-channels">
      <thead>
        <tr><th class="rp-col-wide">Kanal</th><th class="bc-hide-narrow">Dienst</th><th>Aktiv</th><th><span class="bc-sr">Aktionen</span></th></tr>
      </thead>
      <tbody>
        <tr v-for="channel in channels" :key="channel.id">
          <td>
            <span class="bc-row-title"><StatusIcon v-bind="state(channel)" /> <span class="rp-channel">{{ name(channel) }}</span></span>
            <span class="bc-row-sub">
              <span v-if="channel.label" class="rp-mono rp-channel">{{ channel.target }}</span><span class="bc-only-narrow">{{ channel.label ? ' · ' : '' }}{{ TYPES[channel.type] }}</span>
            </span>
            <span v-if="channel.last_error" class="bc-row-sub">{{ channel.last_error }}</span>
          </td>
          <td class="bc-hide-narrow">{{ TYPES[channel.type] }}</td>
          <td><SwitchField :model-value="channel.enabled" :label="`Alarme über ${name(channel)}`" :disabled="rowAction.busy.value" @update:model-value="(value: boolean) => toggle(channel, value)" /></td>
          <td>
            <div class="bc-row-actions">
              <button class="bc-button bc-button--icon" type="button" :title="`Testalarm an ${name(channel)} schicken`" :disabled="rowAction.busy.value" @click="test(channel)">
                <BellRing aria-hidden="true" /><span class="bc-sr">Testalarm an {{ name(channel) }} schicken</span>
              </button>
              <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${name(channel)} entfernen`" :disabled="rowAction.busy.value" @click="remove(channel)">
                <Trash2 aria-hidden="true" /><span class="bc-sr">{{ name(channel) }} entfernen</span>
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="channels" class="rp-hint">Noch kein Kanal eingerichtet. Am schnellsten geht es mit ntfy: App installieren, Thema unten übernehmen, fertig.</p>

    <form class="rp-stack" @submit.prevent="create">
      <h4 class="rp-subtitle">Kanal hinzufügen</h4>
      <ErrorAlert title="Kanal nicht angelegt" :message="error" />
      <div class="rp-grid-2">
        <div>
          <label for="channel-type">Dienst</label>
          <select id="channel-type" v-model="type" class="bc-select" aria-describedby="channel-type-hint">
            <option value="ntfy">ntfy (App fürs Handy, ohne Konto)</option>
            <option value="telegram">Telegram</option>
            <option value="webhook">Webhook (eigenes System)</option>
          </select>
          <p id="channel-type-hint" class="rp-hint">
            <template v-if="type === 'ntfy'">Die App ntfy gibt es für Android und iPhone. Sie zeigt alles an, was in einem Thema ankommt.</template>
            <template v-else-if="type === 'telegram'">Lege in Telegram bei @BotFather einen Bot an und schreib ihm danach eine Nachricht. Erst dann darf er dir antworten.</template>
            <template v-else>Die Plattform schickt jeden Alarm als JSON per POST an deine Adresse, mit den Feldern event, station, title, message, occurred_at und url.</template>
          </p>
        </div>
        <div>
          <label for="channel-label">Bezeichnung (optional)</label>
          <input id="channel-label" v-model="form.label" class="bc-input" maxlength="120" placeholder="z. B. Bereitschaft" />
        </div>
        <template v-if="type === 'ntfy'">
          <div>
            <label for="channel-topic">Thema</label>
            <input id="channel-topic" v-model="form.topic" class="bc-input rp-mono" required maxlength="64" autocomplete="off" :aria-invalid="!!fields.topic" :aria-describedby="describedBy(fields.topic, 'channel-topic', 'channel-topic-hint')" />
            <FieldError for-id="channel-topic" :message="fields.topic" />
            <p id="channel-topic-hint" class="rp-hint">Wer das Thema kennt, kann mitlesen. Lass deshalb die zufälligen Zeichen am Ende stehen.</p>
          </div>
          <div>
            <label for="channel-server">Server</label>
            <input id="channel-server" v-model="form.server" class="bc-input rp-mono" type="url" required :aria-invalid="!!fields.server" :aria-describedby="describedBy(fields.server, 'channel-server')" />
            <FieldError for-id="channel-server" :message="fields.server" />
          </div>
          <div>
            <label for="channel-token">Zugriffstoken (optional)</label>
            <input id="channel-token" v-model="form.token" class="bc-input" type="password" autocomplete="new-password" :aria-invalid="!!fields.token" :aria-describedby="describedBy(fields.token, 'channel-token', 'channel-token-hint')" />
            <FieldError for-id="channel-token" :message="fields.token" />
            <p id="channel-token-hint" class="rp-hint">Nur nötig, wenn der Server eine Anmeldung verlangt.</p>
          </div>
        </template>
        <template v-else-if="type === 'telegram'">
          <div>
            <label for="channel-bot-token">Bot-Token</label>
            <input id="channel-bot-token" v-model="form.bot_token" class="bc-input" type="password" autocomplete="new-password" required :aria-invalid="!!fields.bot_token" :aria-describedby="describedBy(fields.bot_token, 'channel-bot-token')" />
            <FieldError for-id="channel-bot-token" :message="fields.bot_token" />
          </div>
          <div>
            <label for="channel-chat">Chat-ID</label>
            <input id="channel-chat" v-model="form.chat_id" class="bc-input rp-mono" required maxlength="64" autocomplete="off" :aria-invalid="!!fields.chat_id" :aria-describedby="describedBy(fields.chat_id, 'channel-chat', 'channel-chat-hint')" />
            <FieldError for-id="channel-chat" :message="fields.chat_id" />
            <p id="channel-chat-hint" class="rp-hint">Eine Zahl, bei Gruppen mit einem Minus davor. Nach deiner Nachricht an den Bot steht sie unter api.telegram.org/bot&lt;Token&gt;/getUpdates bei „chat“ als „id“.</p>
          </div>
        </template>
        <template v-else>
          <div>
            <label for="channel-url">Adresse</label>
            <input id="channel-url" v-model="form.url" class="bc-input rp-mono" type="url" required placeholder="https://hooks.example.org/alarm" :aria-invalid="!!fields.url" :aria-describedby="describedBy(fields.url, 'channel-url')" />
            <FieldError for-id="channel-url" :message="fields.url" />
          </div>
          <div>
            <label for="channel-secret">Geheimnis (optional)</label>
            <input id="channel-secret" v-model="form.secret" class="bc-input" type="password" autocomplete="new-password" :aria-invalid="!!fields.secret" :aria-describedby="describedBy(fields.secret, 'channel-secret', 'channel-secret-hint')" />
            <FieldError for-id="channel-secret" :message="fields.secret" />
            <p id="channel-secret-hint" class="rp-hint">Damit unterschreibt die Plattform jede Meldung: Die Kopfzeile X-Radio-Signature enthält „sha256=“ und den HMAC-SHA256 des Inhalts.</p>
          </div>
        </template>
      </div>
      <div class="rp-actions"><button class="bc-button" type="submit" :disabled="busy">Kanal hinzufügen</button></div>
    </form>
  </section>
</template>

<style scoped>
/* Ein Thema oder Servername ohne Leerzeichen bricht um, sonst schiebt er die Knöpfe aus dem Bild. */
.rp-channel { overflow-wrap: anywhere; word-break: normal; }

/* Auf dem Handy steht der Fehlertext in voller Breite, Schalter und Knöpfe bekommen darunter eine eigene Zeile. */
@media (max-width: 640px) {
  .rp-channels thead { display: none; }
  .rp-channels, .rp-channels tbody { display: block; }
  .rp-channels tr { display: grid; grid-template-columns: 1fr auto; align-items: center; border-bottom: 1px solid var(--bc-rule-soft); }
  .rp-channels tr:last-child { border-bottom: 0; }
  .rp-channels td { border-bottom: 0; }
  .rp-channels td:first-child { grid-column: 1 / -1; padding-bottom: 0; }
}
</style>
