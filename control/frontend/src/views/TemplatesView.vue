<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { computed, onMounted, ref, watch } from 'vue'
import { Pencil } from '@lucide/vue'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { useFormFocus } from '@/lib/formFocus'
import { confirmAction, listenersSentence, reconnectSentence } from '@/lib/confirm'
import type { OverviewResponse, StreamTemplate } from '@/types'

interface Draft {
  slug: string
  name: string
  codec: 'aac' | 'mp3'
  aac_profile: 'lc' | 'he' | 'he_v2'
  bitrate: number
  samplerate: number
  channels: number
  passthrough_when_source_matches: boolean
  sort: number
  add_to_new_stations: boolean
  add_to_existing_stations: boolean
}

const templates = ref<StreamTemplate[] | null>(null)
/** MP3 kennt nur feste Bitraten, und welche, hängt an der Abtastrate; die Liste kommt vom Server. */
const mp3Bitrates = ref<Record<number, number[]>>({})
const loadError = ref<string | null>(null)
const editing = ref<string | null>(null)
const draft = ref<Draft | null>(null)
const draftForm = ref<HTMLElement | null>(null)
const createButton = ref<HTMLElement | null>(null)
useFormFocus(() => draft.value, draftForm, createButton)
const saved = ref<string | null>(null)
const { busy, error, fields, run } = useForm()
const original = ref<StreamTemplate | null>(null)
const bitrateChoices = computed(() => (draft.value?.codec === 'mp3' ? (mp3Bitrates.value[draft.value.samplerate] ?? []) : []))

// Wechselt der Codec oder die Abtastrate, rückt die Bitrate auf die nächstliegende, die es dort gibt.
watch(bitrateChoices, (choices) => {
  if (!draft.value || choices.length === 0 || choices.includes(draft.value.bitrate)) return
  const wanted = draft.value.bitrate
  draft.value.bitrate = choices.reduce((best, rate) => (Math.abs(rate - wanted) < Math.abs(best - wanted) ? rate : best))
}, { flush: 'sync' })

interface TemplateImpact { stations: { slug: string; name: string; listeners: number | null }[]; listeners: number; listeners_unknown: number }

/** Felder, die im Skript des Encoders stehen; ändert sich eines, starten die betroffenen Encoder neu. */
const ENCODER_FIELDS = ['codec', 'aac_profile', 'bitrate', 'samplerate', 'channels', 'passthrough_when_source_matches', 'sort'] as const

function blank(): Draft {
  return { slug: '', name: '', codec: 'aac', aac_profile: 'lc', bitrate: 96, samplerate: 44100, channels: 2, passthrough_when_source_matches: false, sort: 100, add_to_new_stations: true, add_to_existing_stations: false }
}

function edit(template: StreamTemplate | null): void {
  saved.value = null
  original.value = template
  editing.value = template?.slug ?? null
  draft.value = template
    ? { ...template, aac_profile: template.aac_profile ?? 'lc', add_to_existing_stations: false }
    : blank()
}

async function load(): Promise<void> {
  loadError.value = null
  try {
    const result = await api<{ templates: StreamTemplate[]; mp3_bitrates: Record<number, number[]> }>('GET', '/api/stream-templates')
    templates.value = result.templates
    mp3Bitrates.value = result.mp3_bitrates
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

/** Welche Sender starten mit dem Speichern neu? Null heißt: keiner, die Rückfrage entfällt. */
async function impact(d: Draft): Promise<TemplateImpact | null> {
  if (editing.value && original.value) {
    const before = { ...original.value, aac_profile: original.value.aac_profile ?? 'lc' }
    if (!ENCODER_FIELDS.some((key) => (key === 'aac_profile' ? d.codec === 'aac' && d.aac_profile !== before.aac_profile : d[key] !== before[key]))) return null

    return api<TemplateImpact>('GET', `/api/stream-templates/${editing.value}/impact`)
  }
  if (!d.add_to_existing_stations) return null
  const overview = await api<OverviewResponse>('GET', '/api/overview')
  const stations = overview.stations.filter((s) => s.enabled).map((s) => ({ slug: s.slug, name: s.name, listeners: s.listeners_total }))

  return {
    stations,
    listeners: stations.reduce((sum, s) => sum + (s.listeners ?? 0), 0),
    listeners_unknown: stations.filter((s) => s.listeners === null).length,
  }
}

async function confirmImpact(d: Draft): Promise<boolean> {
  let result: TemplateImpact | null
  try {
    result = await impact(d)
  } catch (e) {
    error.value = `Vor dem Speichern ließ sich nicht ermitteln, welche Sender neu starten: ${errorMessage(e)}`
    return false
  }
  if (!result || result.stations.length === 0) return true
  const count = result.stations.length
  const known = result.listeners_unknown === count ? null : result.listeners
  const reconnect = reconnectSentence(known)

  return confirmAction({
    title: editing.value ? 'Format ändern?' : 'Format bei allen Sendern ergänzen?',
    lines: [
      `${count === 1 ? 'Der Encoder dieses Senders startet' : `Die Encoder dieser ${count} Sender starten`} mit den neuen Werten neu.`,
      `${listenersSentence(known, known === null ? 0 : result.listeners_unknown)}${reconnect ? ` ${reconnect}` : ''}`,
    ],
    items: result.stations.map((s) => (s.listeners === null ? `${s.name} (Hörer unbekannt)` : `${s.name} (${s.listeners} Hörer)`)),
    confirmLabel: editing.value ? 'Format ändern' : 'Format anlegen',
  })
}

async function save(): Promise<void> {
  if (!draft.value) return
  error.value = null
  if (!(await confirmImpact(draft.value))) return
  const body = { ...draft.value, aac_profile: draft.value.codec === 'aac' ? draft.value.aac_profile : null }
  const result = await run(() =>
    editing.value ? api('PATCH', `/api/stream-templates/${editing.value}`, body) : api('POST', '/api/stream-templates', body),
  )
  if (result === undefined) return
  saved.value = editing.value
    ? 'Das Format ist geändert. Alle Sender mit diesem Hörer-Stream bekommen die neuen Werte beim nächsten Abgleich.'
    : 'Das Format ist angelegt.'
  draft.value = null
  editing.value = null
  await load()
}

onMounted(load)
</script>

<template>
  <PageTitle title="Stream-Formate" lead="Aus jedem Format wird bei jedem Sender ein Hörer-Stream, etwa AAC mit 128 kbps. Formate mit „Für neue Sender“ bekommt jeder neu angelegte Sender von selbst." />
  <ErrorAlert :message="loadError" />
  <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p class="bc-alert__title">Gespeichert</p><p>{{ saved }}</p></div>

  <section v-if="draft" class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">{{ editing ? 'Format bearbeiten' : 'Neues Format' }}</h2></div>
    <form ref="draftForm" @submit.prevent="save">
      <div class="bc-panel__body">
        <ErrorAlert title="Nicht gespeichert" :message="error" />
        <div class="bc-formgrid">
          <label for="tpl-name">Name</label>
          <input id="tpl-name" v-model="draft.name" class="bc-input" required maxlength="80" :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'tpl-name')" />
          <FieldError for-id="tpl-name" :message="fields.name" />
          <label for="tpl-slug">Adresskürzel</label>
          <div>
            <input id="tpl-slug" v-model="draft.slug" class="bc-input rp-mono" required maxlength="40" :disabled="!!editing" :aria-invalid="!!fields.slug" :aria-describedby="describedBy(fields.slug, 'tpl-slug', 'tpl-slug-hint')" />
            <FieldError for-id="tpl-slug" :message="fields.slug" />
            <p id="tpl-slug-hint" class="rp-hint">Teil der Stream-Adresse, zum Beispiel /visador/{{ draft.slug || 'aac-high' }}. Später nicht mehr änderbar.</p>
          </div>
          <label for="tpl-codec">Codec</label>
          <select id="tpl-codec" v-model="draft.codec" class="bc-select"><option value="aac">AAC</option><option value="mp3">MP3</option></select>
          <template v-if="draft.codec === 'aac'">
            <label for="tpl-profile">AAC-Profil</label>
            <div>
              <select id="tpl-profile" v-model="draft.aac_profile" class="bc-select" :aria-invalid="!!fields.aac_profile" :aria-describedby="describedBy(fields.aac_profile, 'tpl-profile')">
                <option value="lc">AAC-LC: ab 96 kbps, beste Verträglichkeit</option>
                <option value="he">HE-AAC: 48 bis 96 kbps</option>
                <option value="he_v2">HE-AAC v2: bis 64 kbps, nur Stereo</option>
              </select>
              <FieldError for-id="tpl-profile" :message="fields.aac_profile" />
            </div>
          </template>
          <label for="tpl-bitrate">Bitrate</label>
          <select v-if="draft.codec === 'mp3'" id="tpl-bitrate" v-model.number="draft.bitrate" class="bc-select" :aria-invalid="!!fields.bitrate" :aria-describedby="describedBy(fields.bitrate, 'tpl-bitrate')">
            <option v-for="rate in bitrateChoices" :key="rate" :value="rate">{{ rate }} kbps</option>
          </select>
          <div v-else class="bc-addon"><input id="tpl-bitrate" v-model.number="draft.bitrate" class="bc-input" type="number" min="16" max="320" required :aria-invalid="!!fields.bitrate" :aria-describedby="describedBy(fields.bitrate, 'tpl-bitrate')" /><span>kbps</span></div>
          <FieldError for-id="tpl-bitrate" :message="fields.bitrate" />
          <label for="tpl-samplerate">Abtastrate</label>
          <select id="tpl-samplerate" v-model.number="draft.samplerate" class="bc-select" :aria-invalid="!!fields.samplerate" :aria-describedby="describedBy(fields.samplerate, 'tpl-samplerate')">
            <option :value="22050">22,05 kHz</option><option :value="32000">32 kHz</option><option :value="44100">44,1 kHz</option><option :value="48000">48 kHz</option>
          </select>
          <FieldError for-id="tpl-samplerate" :message="fields.samplerate" />
          <label for="tpl-channels">Kanäle</label>
          <select id="tpl-channels" v-model.number="draft.channels" class="bc-select" :aria-invalid="!!fields.channels" :aria-describedby="describedBy(fields.channels, 'tpl-channels')"><option :value="2">Stereo</option><option :value="1">Mono</option></select>
          <FieldError for-id="tpl-channels" :message="fields.channels" />
          <label for="tpl-sort">Reihenfolge</label>
          <input id="tpl-sort" v-model.number="draft.sort" class="bc-input" type="number" min="0" max="1000" />
          <span class="bc-formgrid__label">Unverändert durchreichen</span>
          <div>
            <SwitchField v-model="draft.passthrough_when_source_matches" label="Unverändert durchreichen" :aria-describedby="describedBy(fields.passthrough_when_source_matches, 'tpl-passthrough', 'tpl-passthrough-hint')" />
            <FieldError for-id="tpl-passthrough" :message="fields.passthrough_when_source_matches" />
            <p id="tpl-passthrough-hint" class="rp-hint">Kommt die Zuspielung im selben Format, geht sie ohne neue Codierung an die Hörer. Das spart Rechenzeit und Qualität.</p>
          </div>
          <span class="bc-formgrid__label">Für neue Sender</span>
          <SwitchField v-model="draft.add_to_new_stations" label="Für neue Sender" />
          <template v-if="!editing">
            <span class="bc-formgrid__label">Bei bestehenden Sendern ergänzen</span>
            <SwitchField v-model="draft.add_to_existing_stations" label="Bei bestehenden Sendern ergänzen" />
          </template>
        </div>
      </div>
      <div class="bc-panel__foot">
        <button class="bc-button bc-button--secondary" type="button" @click="draft = null">Abbrechen</button>
        <button class="bc-button" type="submit" :disabled="busy">Speichern</button>
      </div>
    </form>
  </section>

  <section class="bc-panel">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Formate</h2>
      <button v-if="!draft" ref="createButton" class="bc-button" type="button" @click="edit(null)">Neues Format</button>
    </div>
    <p v-if="!templates && !loadError" class="rp-loading bc-panel__body" role="status">Lade die Formate …</p>
    <p v-else-if="templates && templates.length === 0" class="rp-empty">Noch kein Format. Mit „Neues Format“ legst du das erste an; jeder Sender bekommt daraus einen Hörer-Stream.</p>
    <div v-else-if="templates" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Format</th><th class="bc-hide-narrow">Codec und Bitrate</th><th class="bc-hide-narrow">Neue Sender</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="template in templates" :key="template.slug">
            <td>
              <span class="bc-row-title">{{ template.name }}</span>
              <span class="bc-row-sub"><span class="rp-mono">{{ template.slug }}</span><span class="bc-only-narrow"> · {{ template.format_label }}</span></span>
            </td>
            <td class="bc-hide-narrow">{{ template.format_label }}<span v-if="template.passthrough_when_source_matches" class="rp-muted"> · durchreichen, wenn passend</span></td>
            <td class="bc-hide-narrow"><StatusIcon :state="template.add_to_new_stations ? 'ok' : 'off'" :label="template.add_to_new_stations ? 'ja' : 'nein'" show-label /></td>
            <td>
              <div class="bc-row-actions">
                <button class="bc-button bc-button--icon" type="button" :title="`${template.name} bearbeiten`" :data-testid="`template-edit-${template.slug}`" @click="edit(template)">
                  <Pencil aria-hidden="true" /><span class="bc-sr">{{ template.name }} bearbeiten</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
