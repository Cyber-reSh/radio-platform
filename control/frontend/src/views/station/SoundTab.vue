<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { confirmAction, listenersSentence } from '@/lib/confirm'
import { stationListeners } from '@/lib/impact'
import { changedKeys, debounce, describePlan, formatTime, type PreviewState, type SoundChange, type SoundDescription, type SoundResponse, type SoundState, type SoundValue } from '@/lib/sound'
import type { StationDetail } from '@/types'
import SoundMeters from './SoundMeters.vue'
import SoundStage from './SoundStage.vue'
import SwitchDialog from './SwitchDialog.vue'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const description = ref<SoundDescription | null>(null)
const sound = ref<SoundState | null>(null)
const error = ref('')
const notice = ref<string | null>(null)
const preview = ref<PreviewState | null>(null)
const previewError = ref('')
const audio = ref<HTMLAudioElement | null>(null)
const switchTarget = ref<boolean | null>(null)
const switchListeners = ref<number | null>(null)
const busy = ref(false)
/** Reglerwerte, die noch auf dem Weg zur Steuerung sind. */
const pending: Record<string, SoundValue> = {}

const base = computed(() => `/api/stations/${props.station.slug}/sound`)
const canEdit = computed(() => sound.value?.can_edit === true)
const changed = computed(() => (sound.value ? changedKeys(sound.value.draft, sound.value.on_air).length : 0))
const streamUrl = computed(() => `${base.value}/preview/stream`)

async function load(): Promise<void> {
  try {
    const result = await api<SoundResponse>('GET', base.value)
    description.value = result.parameters
    sound.value = result.sound
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function accept(change: SoundChange): void {
  sound.value = change.sound
  notice.value = change.notice
}

let draftSender = debounce(() => void sendDraft(), 150)

async function sendDraft(): Promise<void> {
  const values = { ...pending }
  for (const key of Object.keys(values)) delete pending[key]
  if (Object.keys(values).length === 0) return
  try {
    accept(await api<SoundChange>('PUT', `${base.value}/draft`, { values }))
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
    await load()
  }
}

function change(key: string, value: SoundValue): void {
  if (!sound.value) return
  // Die Anzeige folgt sofort; die Steuerung bekommt die Werte gebündelt nach der eingestellten Wartezeit.
  sound.value.draft = { ...sound.value.draft, [key]: value }
  pending[key] = value
  draftSender.call()
}

async function choosePreset(event: Event): Promise<void> {
  const preset = (event.target as HTMLSelectElement).value
  if (!preset || preset === 'custom') return
  draftSender.cancel()
  for (const key of Object.keys(pending)) delete pending[key]
  await act(() => api<SoundChange>('PUT', `${base.value}/draft`, { preset }))
}

async function act(call: () => Promise<SoundChange>): Promise<void> {
  busy.value = true
  try {
    accept(await call())
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function applyDraft(): Promise<void> {
  draftSender.flush()
  const { total } = await stationListeners(props.station.slug)
  const live = sound.value?.enabled === true
  const ok = await confirmAction({
    title: 'Entwurf auf Sendung übernehmen?',
    lines: live
      ? [`${changed.value === 1 ? '1 Regler ändert' : `${changed.value} Regler ändern`} sich auf Sendung, mit einer kurzen Überblendung.`, total ? `${listenersSentence(total)} ${total === 1 ? 'Er hört' : 'Sie hören'} die Änderung sofort.` : listenersSentence(total)]
      : ['Die Bearbeitung ist auf Sendung aus. Die Werte gelten, sobald du sie einschaltest; die Hörer merken jetzt nichts.'],
    confirmLabel: 'Übernehmen',
  })
  if (ok) await act(() => api<SoundChange>('POST', `${base.value}/apply`))
}

async function discardDraft(): Promise<void> {
  draftSender.cancel()
  await act(() => api<SoundChange>('POST', `${base.value}/discard`))
}

async function openSwitch(target: boolean): Promise<void> {
  switchListeners.value = (await stationListeners(props.station.slug)).total
  switchTarget.value = target
}

function switched(change: SoundChange): void {
  accept(change)
  switchTarget.value = null
}

async function cancelPlan(): Promise<void> {
  busy.value = true
  try {
    sound.value = (await api<{ sound: SoundState }>('DELETE', `${base.value}/plan`)).sound
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function previewAction(action: 'start' | 'stop' | 'original' | 'processed'): Promise<void> {
  try {
    preview.value = (await api<{ preview: PreviewState }>('POST', `${base.value}/preview`, { action })).preview
    previewError.value = ''
    if (action === 'start') {
      draftSender.flush()
      // Neu laden, damit der Player nicht an einem beendeten Stream hängt.
      audio.value?.load()
      await audio.value?.play().catch(() => undefined)
    }
    if (action === 'stop') audio.value?.pause()
  } catch (e) {
    previewError.value = errorMessage(e)
  }
}

function onAudioError(): void {
  if (preview.value?.active) previewError.value = 'Der Vorhör-Stream ist abgebrochen. Starte das Vorhören erneut.'
}

onMounted(load)
onBeforeUnmount(() => {
  draftSender.flush()
  if (preview.value?.active) void api('POST', `${base.value}/preview`, { action: 'stop' }).catch(() => undefined)
})

// Die Wartezeit nach einer Reglerbewegung kommt aus den Einstellungen der Plattform.
watch(() => sound.value?.settings.draft_debounce_ms, (ms) => {
  if (ms === undefined) return
  draftSender.flush()
  draftSender = debounce(() => void sendDraft(), ms)
})
</script>

<template>
  <div class="bc-panel__body rp-sound">
    <ErrorAlert title="Klang nicht geladen" :message="error" />
    <p v-if="!sound && !error" class="rp-loading" role="status">Lade die Klangeinstellungen …</p>
    <template v-if="sound && description">
      <div v-if="notice" class="bc-alert bc-alert--warn" role="status" data-testid="sound-notice"><p class="bc-alert__title">Noch nicht im Encoder</p><p>{{ notice }}</p></div>

      <section class="rp-sound-head" aria-labelledby="sound-air-title">
        <div>
          <h3 id="sound-air-title" class="rp-subtitle">Auf Sendung</h3>
          <p class="rp-actions">
            <StatusIcon :state="sound.enabled ? 'ok' : 'off'" :label="sound.enabled ? 'Bearbeitung an' : 'Bearbeitung aus'" show-label data-testid="sound-enabled" />
            <span v-if="sound.applied_at" class="rp-hint">Werte zuletzt übernommen {{ formatTime(sound.applied_at) }}{{ sound.applied_by ? ` von ${sound.applied_by}` : '' }}</span>
          </p>
          <p v-if="sound.switch_restarts" class="rp-hint">Das Umschalten startet den Encoder neu, weil Streams oder fremde Server die Zuspielung unverändert weitergeben.</p>
        </div>
        <div v-if="canEdit" class="rp-actions">
          <button class="bc-button" type="button" :disabled="busy" data-testid="sound-switch" @click="openSwitch(!sound.enabled)">
            {{ sound.enabled ? 'Ausschalten …' : 'Einschalten …' }}
          </button>
        </div>
      </section>

      <div v-if="sound.plan" class="bc-alert bc-alert--warn" role="status" data-testid="sound-plan">
        <p class="bc-alert__title">Umstellung geplant</p>
        <p>{{ describePlan(sound.plan) }}<template v-if="sound.plan.created_by"> Geplant von {{ sound.plan.created_by }}.</template></p>
        <p v-if="canEdit"><button class="bc-button bc-button--secondary" type="button" :disabled="busy" data-testid="plan-cancel" @click="cancelPlan">Plan abbrechen</button></p>
      </div>

      <SoundMeters :slug="station.slug" :interval-ms="sound.settings.meter_interval_ms" />

      <section class="rp-sound-preview" aria-labelledby="sound-preview-title">
        <h3 id="sound-preview-title" class="rp-subtitle">Vorhören</h3>
        <p class="rp-hint">
          Der Vorhör-Stream spielt den Entwurf, ohne die Sendung zu ändern. Ohne Hörer endet er nach {{ sound.settings.preview_idle_seconds }} Sekunden von selbst.
        </p>
        <div v-if="canEdit" class="rp-actions">
          <button v-if="!preview?.active" class="bc-button bc-button--secondary" type="button" data-testid="preview-start" @click="previewAction('start')">Vorhören starten</button>
          <template v-else>
            <button class="bc-button bc-button--secondary" type="button" :aria-pressed="preview.processed" data-testid="preview-processed" @click="previewAction('processed')">Bearbeitet</button>
            <button class="bc-button bc-button--secondary" type="button" :aria-pressed="!preview.processed" data-testid="preview-original" @click="previewAction('original')">Original</button>
            <button class="bc-button bc-button--secondary" type="button" data-testid="preview-stop" @click="previewAction('stop')">Beenden</button>
          </template>
        </div>
        <p v-else class="rp-hint">Vorhören dürfen Sender-Admins.</p>
        <audio v-if="canEdit" v-show="preview?.active" ref="audio" :src="preview?.active ? streamUrl : undefined" preload="none" controls class="rp-sound-preview__player" @error="onAudioError"></audio>
        <ErrorAlert title="Vorhören nicht möglich" :message="previewError" />
      </section>

      <section aria-labelledby="sound-draft-title">
        <div class="rp-sound-draft-head">
          <h3 id="sound-draft-title" class="rp-subtitle">Entwurf</h3>
          <label for="sound-preset" class="bc-sr">Voreinstellung</label>
          <select id="sound-preset" class="bc-select" :value="sound.draft_preset" :disabled="!canEdit || busy" data-testid="sound-preset" @change="choosePreset">
            <option value="custom" disabled>Eigene Einstellung</option>
            <option v-for="preset in description.presets" :key="preset.key" :value="preset.key">{{ preset.label }}</option>
          </select>
        </div>
        <p class="rp-hint">{{ description.presets.find((p) => p.key === sound!.draft_preset)?.description ?? 'Eigene Einstellung aus geänderten Reglern.' }}</p>
        <p v-if="!canEdit" class="rp-hint">Die Regler ändern Sender-Admins. Du siehst die Werte und die Pegel.</p>
        <div class="rp-sound-stages">
          <SoundStage
            v-for="stage in description.stages"
            :key="stage.key"
            :stage="stage"
            :parameters="description.parameters"
            :draft="sound.draft"
            :on-air="sound.on_air"
            :can-edit="canEdit"
            @change="change"
          />
        </div>
      </section>
    </template>
  </div>
  <div v-if="sound && canEdit" class="bc-panel__foot rp-sound-foot">
    <span class="rp-hint" data-testid="sound-changed">{{ changed === 0 ? 'Der Entwurf entspricht der Sendung.' : `${changed === 1 ? '1 Regler weicht' : `${changed} Regler weichen`} von der Sendung ab.` }}</span>
    <button class="bc-button bc-button--secondary" type="button" :disabled="busy || changed === 0" data-testid="sound-discard" @click="discardDraft">Entwurf verwerfen</button>
    <button class="bc-button" type="button" :disabled="busy || changed === 0" data-testid="sound-apply" @click="applyDraft">Auf Sendung übernehmen</button>
  </div>
  <SwitchDialog
    v-if="switchTarget !== null && sound"
    :slug="station.slug"
    :station-name="station.name"
    :target="switchTarget"
    :restarts="sound.switch_restarts"
    :listeners="switchListeners"
    @done="switched"
    @close="switchTarget = null"
  />
</template>
