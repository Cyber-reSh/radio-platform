<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { Plus, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import PlayerEmbedCode from '@/components/PlayerEmbedCode.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { focusFirstField } from '@/lib/formFocus'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { changedOptions, contrastWarning, cornerLabels, formLabels, meterLabels, previewConfig, styleLabels, targetWarnings, themeLabels } from '@/lib/players'
import { RadioPlayer } from '@/player/element'
import type { NowPlayingData, PlayerOptions } from '@/player/types'
import type { PlayersResponse, PlayerWidget, StationDetail, StationStream } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
if (!customElements.get('radio-player')) customElements.define('radio-player', RadioPlayer)

const data = ref<PlayersResponse | null>(null)
const streams = ref<StationStream[]>([])
const loadError = ref<string | null>(null)
const selectedId = ref<string | null>(null)
const draft = ref<{ name: string; src: string; enabled: boolean; options: PlayerOptions } | null>(null)
const message = ref<string | null>(null)
const pageTone = ref<'light' | 'dark'>('light')
const copied = ref<string | null>(null)
const preview = ref<RadioPlayer | null>(null)
const createForm = useForm()
const builder = ref<HTMLElement | null>(null)
const saveForm = useForm()

const selected = computed(() => data.value?.players.find((p) => p.id === selectedId.value) ?? null)
const warning = computed(() => (draft.value ? contrastWarning(draft.value.options) : null))
const unreachable = computed(() => (data.value && draft.value ? targetWarnings(draft.value.options, data.value.embed, streams.value) : []))
const dirty = computed(() => {
  const p = selected.value
  const d = draft.value
  if (!p || !d) return false
  return p.name !== d.name || p.src !== d.src || p.enabled !== d.enabled || Object.keys(changedOptions(p.options, d.options)).length > 0
})
const fields = computed(() => saveForm.fields.value)
/** Feldfehler der API kommen als `options.cover` oder `cover`; beide landen am selben Feld. */
function fieldError(key: string): string | undefined {
  return fields.value[`options.${key}`] ?? fields.value[key]
}

async function load(): Promise<void> {
  loadError.value = null
  try {
    const [p, s] = await Promise.all([
      api<PlayersResponse>('GET', `/api/stations/${props.station.slug}/players`),
      api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`),
    ])
    data.value = p
    streams.value = s.streams.filter((stream) => stream.enabled)
    if (!selectedId.value || !p.players.some((x) => x.id === selectedId.value)) select(p.players[0] ?? null)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

function select(player: PlayerWidget | null): void {
  selectedId.value = player?.id ?? null
  draft.value = player ? { name: player.name, src: player.src, enabled: player.enabled, options: { ...player.options } } : null
  message.value = null
}

async function create(): Promise<void> {
  if (!data.value) return
  message.value = null
  const stream = streams.value.find((s) => s.codec === 'aac') ?? streams.value[0]
  const fallback = streams.value.find((s) => s.codec === 'mp3' && s.template !== stream?.template)
  const count = data.value.players.length + 1
  const result = await createForm.run(() => api<PlayerWidget>('POST', `/api/stations/${props.station.slug}/players`, {
    name: count === 1 ? 'Player' : `Player ${count}`,
    options: { stream: stream?.template ?? null, fallback_stream: fallback?.template ?? null },
  }))
  if (!result) return
  data.value.players.push(result)
  select(result)
  message.value = 'Der Player ist angelegt. Passe ihn an, speichere und kopiere den Code in deine Website.'
  await nextTick()
  focusFirstField(builder.value)
}

async function save(): Promise<void> {
  const p = selected.value
  const d = draft.value
  if (!p || !d) return
  message.value = null
  const body: Record<string, unknown> = {}
  if (p.name !== d.name) body.name = d.name
  if (p.src !== d.src) body.src = d.src
  if (p.enabled !== d.enabled) body.enabled = d.enabled
  const options = changedOptions(p.options, d.options)
  if (Object.keys(options).length) body.options = options
  const result = await saveForm.run(() => api<PlayerWidget>('PATCH', `/api/stations/${props.station.slug}/players/${p.id}`, body))
  if (!result || !data.value) return
  const index = data.value.players.findIndex((x) => x.id === result.id)
  data.value.players.splice(index, 1, result)
  select(result)
  message.value = 'Gespeichert. Eingebettete Player übernehmen die Änderung beim nächsten Laden der Seite.'
}

async function remove(player: PlayerWidget): Promise<void> {
  const ok = await confirmAction({
    title: `${player.name} löschen?`,
    lines: ['Websites, die diesen Player eingebettet haben, zeigen danach nur noch einen Link „Radio hören“. Die Statistik dieses Players bleibt erhalten.'],
    confirmLabel: 'Player löschen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await saveForm.run(() => api<unknown>('DELETE', `/api/stations/${props.station.slug}/players/${player.id}`))
  if (result === undefined && saveForm.error.value) return
  if (data.value) data.value.players = data.value.players.filter((x) => x.id !== player.id)
  select(data.value?.players[0] ?? null)
  message.value = `${player.name} ist gelöscht.`
}

/** Vorschau folgt jedem Feld sofort, ohne zu speichern. */
function updatePreview(): void {
  const el = preview.value
  const d = draft.value
  const p = selected.value
  if (!el || !d || !p || !data.value) return
  el.config = previewConfig({ id: p.id, src: d.src }, { ...d.options }, data.value.embed, props.station.name, streams.value)
  el.nowPlaying = sample.value
}

const sample = computed<NowPlayingData>(() => ({
  station: { name: props.station.name, color: null, logo_url: null },
  live: true,
  show: { name: 'Beispielsendung', start: new Date(Date.now() - 30 * 60_000).toISOString(), end: new Date(Date.now() + 90 * 60_000).toISOString() },
  track: { artist: 'Beispiel', title: 'So sieht ein Titel aus', cover_url: null, started_at: new Date().toISOString() },
  history: [{ artist: 'Beispiel', title: 'Der Titel davor', cover_url: null, started_at: new Date(Date.now() - 4 * 60_000).toISOString() }],
  listeners: 128,
}))

watch(draft, () => void nextTick(updatePreview), { deep: true })
watch(preview, updatePreview)
onMounted(load)

function streamLabel(s: StationStream): string {
  return `${s.name} (${s.codec.toUpperCase()} ${s.bitrate} kbit/s)`
}
</script>

<template>
  <div class="bc-panel__body rp-stack">
    <ErrorAlert :message="loadError" />
    <p v-if="!data && !loadError" class="rp-loading" role="status">Lade die Player des Senders …</p>
    <template v-if="data">
      <section class="rp-stack" aria-labelledby="players-title">
        <h3 id="players-title" class="rp-section-title">Player zum Einbetten</h3>
        <p class="rp-hint">
          Ein Player ist ein fertiger Radioplayer für deine Website: Titel, Cover und Pegel laufen mit, Hörer starten mit einem Klick. Jeder Player hat
          eine eigene Kennung für die Statistik, so siehst du, wie viele über welche Seite hören.
        </p>
        <ErrorAlert title="Player nicht angelegt" :message="createForm.error.value" />
        <table v-if="data.players.length" class="bc-table" data-testid="players-list">
          <thead><tr><th class="rp-col-wide">Player</th><th class="bc-hide-narrow">Form</th><th class="bc-hide-narrow">Kennung</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
          <tbody>
            <tr v-for="player in data.players" :key="player.id" :class="{ 'rp-row--current': player.id === selectedId }">
              <td>
                <span class="bc-row-title">
                  <StatusIcon :state="player.enabled ? 'ok' : 'off'" :label="player.enabled ? 'Eingeschaltet' : 'Ausgeschaltet'" />
                  <button class="rp-link-button" type="button" :aria-current="player.id === selectedId ? 'true' : undefined" @click="select(player)">{{ player.name }}</button>
                </span>
                <span class="bc-row-sub bc-only-narrow">{{ formLabels[player.options.form] }} · {{ player.src }}</span>
              </td>
              <td class="bc-hide-narrow">{{ formLabels[player.options.form] }}</td>
              <td class="bc-hide-narrow rp-mono">{{ player.src }}</td>
              <td class="rp-row-actions">
                <button v-if="manage" class="bc-button bc-button--icon" type="button" :title="`${player.name} löschen`" :disabled="saveForm.busy.value" @click="remove(player)">
                  <Trash2 aria-hidden="true" /><span class="bc-sr">{{ player.name }} löschen</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-else class="rp-empty">Noch kein Player angelegt. Lege den ersten an, die Vorgaben passen schon zum Sender.</p>
        <p v-if="!streams.length" class="rp-hint">Für einen Player braucht der Sender mindestens einen eingeschalteten Hörer-Stream.</p>
        <div v-if="manage" class="rp-actions">
          <button class="bc-button" type="button" data-testid="player-create" :disabled="createForm.busy.value || !streams.length || data.players.length >= data.limits.max_per_station" @click="create">
            <Plus aria-hidden="true" /> Player anlegen
          </button>
          <p v-if="data.players.length >= data.limits.max_per_station" class="rp-hint">Ein Sender kann höchstens {{ data.limits.max_per_station }} Player anlegen.</p>
        </div>
      </section>

      <div v-if="message" class="bc-alert bc-alert--ok" role="status" data-testid="players-message"><p>{{ message }}</p></div>

      <form v-if="draft && selected" ref="builder" class="rp-builder" @submit.prevent="save">
        <div class="rp-builder__form rp-stack">
          <ErrorAlert title="Nicht gespeichert" :message="saveForm.error.value" />

          <fieldset class="rp-builder__group" :disabled="!manage">
            <legend>Aussehen</legend>
            <div class="bc-formgrid">
              <label for="player-style">Stil</label>
              <select id="player-style" v-model="draft.options.style" class="bc-input">
                <option v-for="(label, key) in styleLabels" :key="key" :value="key">{{ label }}</option>
              </select>
              <label for="player-form">Form</label>
              <select id="player-form" v-model="draft.options.form" class="bc-input">
                <option v-for="(label, key) in formLabels" :key="key" :value="key">{{ label }}</option>
              </select>
              <template v-if="draft.options.form === 'capsule' || draft.options.form === 'bar'">
                <label for="player-corner">Platz auf der Seite</label>
                <select id="player-corner" v-model="draft.options.corner" class="bc-input">
                  <option v-for="(label, key) in cornerLabels" :key="key" :value="key">{{ label }}</option>
                </select>
                <label for="player-offset">Abstand zum Rand</label>
                <div>
                  <input id="player-offset" v-model.number="draft.options.offset" class="bc-input" type="number" min="0" max="64" step="1" :aria-invalid="!!fieldError('offset')" :aria-describedby="describedBy(fieldError('offset'), 'player-offset')" />
                  <FieldError for-id="player-offset" :message="fieldError('offset')" />
                </div>
              </template>
              <label for="player-theme">Hell oder dunkel</label>
              <select id="player-theme" v-model="draft.options.theme" class="bc-input">
                <option v-for="(label, key) in themeLabels" :key="key" :value="key">{{ label }}</option>
              </select>
              <label for="player-accent">Akzentfarbe</label>
              <div>
                <input id="player-accent" v-model="draft.options.accent" class="rp-color" type="color" :aria-invalid="!!fieldError('accent')" :aria-describedby="describedBy(fieldError('accent'), 'player-accent')" />
                <FieldError for-id="player-accent" :message="fieldError('accent')" />
              </div>
              <span id="player-bg-label" class="bc-formgrid__label">Eigene Hintergrundfarbe</span>
              <div class="rp-inline-action">
                <SwitchField :model-value="draft.options.background !== null" label="Eigene Hintergrundfarbe" aria-labelledby="player-bg-label" @update:model-value="draft.options.background = $event ? '#ffffff' : null" />
                <input v-if="draft.options.background !== null" v-model="draft.options.background" class="rp-color" type="color" aria-label="Hintergrundfarbe" />
              </div>
              <span id="player-logo-label" class="bc-formgrid__label">Logo zeigen</span>
              <SwitchField v-model="draft.options.logo" label="Logo zeigen" aria-labelledby="player-logo-label" />
              <span id="player-cover-label" class="bc-formgrid__label">Cover zeigen</span>
              <div>
                <SwitchField v-model="draft.options.cover" label="Cover zeigen" aria-labelledby="player-cover-label" data-testid="player-cover" />
                <p class="rp-hint">Sucht zum laufenden Titel das Cover. Ohne Cover zeigt der Player das Logo oder die Initialen des Senders.</p>
              </div>
              <label for="player-meter">Pegelanzeige</label>
              <div>
                <select id="player-meter" v-model="draft.options.meter" class="bc-input">
                  <option v-for="(label, key) in meterLabels" :key="key" :value="key">{{ label }}</option>
                </select>
                <p class="rp-hint">Misst den laufenden Ton im Browser. Wo der Browser das nicht erlaubt, etwa auf dem iPhone, zeigt sie die Messwerte des Senders.</p>
              </div>
            </div>
            <div v-if="warning" class="bc-alert bc-alert--warn" role="status" data-testid="contrast-warning"><p>{{ warning }}</p></div>
          </fieldset>

          <fieldset class="rp-builder__group" :disabled="!manage">
            <legend>Inhalt</legend>
            <div v-if="unreachable.length" class="bc-alert bc-alert--warn" role="status" data-testid="player-targets"><p v-for="line in unreachable" :key="line">{{ line }}</p></div>
            <div class="bc-formgrid">
              <label for="player-name">Name</label>
              <div>
                <input id="player-name" v-model="draft.name" class="bc-input" required maxlength="80" :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'player-name')" />
                <FieldError for-id="player-name" :message="fields.name" />
              </div>
              <label for="player-stream">Stream</label>
              <div>
                <select id="player-stream" v-model="draft.options.stream" class="bc-input" :aria-invalid="!!fieldError('stream')" :aria-describedby="describedBy(fieldError('stream'), 'player-stream')">
                  <option v-for="s in streams" :key="s.template" :value="s.template">{{ streamLabel(s) }}</option>
                </select>
                <FieldError for-id="player-stream" :message="fieldError('stream')" />
              </div>
              <label for="player-fallback">Ersatz, wenn AAC nicht geht</label>
              <div>
                <select id="player-fallback" v-model="draft.options.fallback_stream" class="bc-input" :aria-invalid="!!fieldError('fallback_stream')" :aria-describedby="describedBy(fieldError('fallback_stream'), 'player-fallback')">
                  <option :value="null">Kein Ersatz</option>
                  <option v-for="s in streams" :key="s.template" :value="s.template">{{ streamLabel(s) }}</option>
                </select>
                <FieldError for-id="player-fallback" :message="fieldError('fallback_stream')" />
              </div>
              <span id="player-hls-label" class="bc-formgrid__label">HLS zuerst</span>
              <div>
                <SwitchField v-model="draft.options.hls" label="HLS zuerst, der Stream als Rückfall" :disabled="!station.hls?.enabled && !draft.options.hls" aria-labelledby="player-hls-label" data-testid="player-hls" />
                <p class="rp-hint">{{ station.hls?.enabled ? 'Der Player beginnt mit HLS und wechselt die Qualität je nach Verbindung. Klappt HLS nicht, spielt er den Stream von oben.' : 'HLS ist bei diesem Sender ausgeschaltet. Schalte es im Reiter „Allgemein“ ein.' }}</p>
                <FieldError for-id="player-hls" :message="fieldError('hls')" />
              </div>
              <span id="player-show-label" class="bc-formgrid__label">Laufende Sendung zeigen</span>
              <div>
                <SwitchField v-model="draft.options.show" label="Laufende Sendung zeigen" aria-labelledby="player-show-label" data-testid="player-show" />
                <p class="rp-hint">Kommt aus dem Reiter „Sendeplan“ und wechselt von selbst. Läuft nach Plan keine Sendung, steht dort nur der Sender.</p>
              </div>
              <span id="player-history-label" class="bc-formgrid__label">Zuletzt gespielt</span>
              <div class="rp-inline-action">
                <SwitchField v-model="draft.options.history" label="Zuletzt gespielte Titel zeigen" aria-labelledby="player-history-label" />
                <label v-if="draft.options.history" class="rp-inline-label">Anzahl
                  <input id="player-history-length" v-model.number="draft.options.history_length" class="bc-input rp-input-short" type="number" min="1" :max="data.limits.history_max" step="1" :aria-invalid="!!fieldError('history_length')" :aria-describedby="describedBy(fieldError('history_length'), 'player-history-length')" />
                </label>
                <FieldError for-id="player-history-length" :message="fieldError('history_length')" />
              </div>
              <span id="player-listeners-label" class="bc-formgrid__label">Hörerzahl zeigen</span>
              <SwitchField v-model="draft.options.listeners" label="Hörerzahl zeigen" aria-labelledby="player-listeners-label" />
              <label for="player-button-text">Text auf dem Knopf</label>
              <div>
                <input id="player-button-text" v-model="draft.options.button_text" class="bc-input" maxlength="40" :aria-invalid="!!fieldError('button_text')" :aria-describedby="describedBy(fieldError('button_text'), 'player-button-text')" />
                <FieldError for-id="player-button-text" :message="fieldError('button_text')" />
              </div>
              <label for="player-volume">Startlautstärke</label>
              <div class="rp-inline-action">
                <input id="player-volume" v-model.number="draft.options.volume" type="range" min="0" max="100" step="5" />
                <span class="rp-mono">{{ draft.options.volume }} %</span>
              </div>
              <template v-if="data.embed.hosts.length || draft.options.host">
                <label for="player-host">Adresse</label>
                <div>
                  <select id="player-host" v-model="draft.options.host" class="bc-input" :aria-invalid="!!fieldError('host')" :aria-describedby="describedBy(fieldError('host'), 'player-host')">
                    <option :value="null">Hörer-Adresse ({{ data.embed.base_url.replace('https://', '') }})</option>
                    <option v-for="h in data.embed.hosts" :key="h" :value="h">{{ h }}</option>
                    <option v-if="draft.options.host && !data.embed.hosts.includes(draft.options.host)" :value="draft.options.host" disabled>{{ draft.options.host }} (nicht erreichbar)</option>
                  </select>
                  <FieldError for-id="player-host" :message="fieldError('host')" />
                </div>
              </template>
              <span id="player-enabled-label" class="bc-formgrid__label">Eingeschaltet</span>
              <div>
                <SwitchField v-model="draft.enabled" label="Player eingeschaltet" aria-labelledby="player-enabled-label" />
                <p class="rp-hint">Ausgeschaltet zeigen eingebettete Player nur einen Link „Radio hören“.</p>
              </div>
            </div>
          </fieldset>

          <fieldset class="rp-builder__group" :disabled="!manage">
            <legend>Statistik</legend>
            <div class="bc-formgrid">
              <label for="player-src">Kennung</label>
              <div>
                <input id="player-src" v-model="draft.src" class="bc-input rp-mono" required maxlength="40" pattern="[a-z0-9\-]{2,40}" :aria-invalid="!!fields.src" :aria-describedby="describedBy(fields.src, 'player-src', 'player-src-hint')" />
                <FieldError for-id="player-src" :message="fields.src" />
                <p id="player-src-hint" class="rp-hint">Steht als <code class="rp-mono">?src=</code> an jedem Stream dieses Players. In der Statistik siehst du die Hörer je Kennung. Kleinbuchstaben, Ziffern und Bindestrich.</p>
              </div>
            </div>
          </fieldset>

          <div v-if="manage" class="rp-actions">
            <button class="bc-button" type="submit" data-testid="player-save" :disabled="saveForm.busy.value || !dirty">Speichern</button>
            <button class="bc-button bc-button--secondary" type="button" :disabled="!dirty" @click="select(selected)">Änderungen verwerfen</button>
          </div>
        </div>

        <aside class="rp-builder__side rp-stack" aria-label="Vorschau und Einbettungscode">
          <div class="rp-builder__preview-head">
            <h4 class="rp-subtitle">Vorschau</h4>
            <div class="rp-segment" role="group" aria-label="Hintergrund der Vorschau">
              <button type="button" :aria-pressed="pageTone === 'light'" @click="pageTone = 'light'">Helle Seite</button>
              <button type="button" :aria-pressed="pageTone === 'dark'" @click="pageTone = 'dark'">Dunkle Seite</button>
            </div>
          </div>
          <div class="rp-guestpage" :class="`rp-guestpage--${pageTone}`" :data-form="draft.options.form" :data-corner="draft.options.corner" data-testid="player-preview">
            <div class="rp-guestpage__mock" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
            <div class="rp-guestpage__slot">
              <radio-player ref="preview" data-inline data-preview></radio-player>
            </div>
          </div>
          <p class="rp-hint">Die Vorschau zeigt Beispieltitel. Auf deiner Website laufen Titel und Cover des Senders; Wiedergabe startet erst nach einem Klick.</p>

          <section class="rp-stack" aria-labelledby="embed-title">
            <h4 id="embed-title" class="rp-subtitle">Einbettungscode</h4>
            <p v-if="dirty" class="bc-alert bc-alert--warn" role="status">Speichere zuerst. Der Code lädt immer den gespeicherten Stand.</p>
            <p class="rp-hint">Füge den Code in deine Website ein, etwa im HTML-Block deines Baukastens. Schwebende Formen erscheinen in der gewählten Ecke, die Karte genau an der Stelle des Codes.</p>
            <PlayerEmbedCode v-model:copied="copied" :player="selected" :embed="data.embed" />
          </section>
        </aside>
      </form>
    </template>
  </div>
</template>
