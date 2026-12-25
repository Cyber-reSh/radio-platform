<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import { scheduleEmbedCode, themeLabels } from '@/lib/players'
import type { PlayerOptions } from '@/player/types'
import type { StationDetail } from '@/types'

interface Publication { public: boolean; url: string; json_url: string; days: number }

/** `empty`: Im Plan steht noch keine Sendung. */
const props = defineProps<{ station: StationDetail; manage: boolean; empty: boolean }>()
const data = ref<Publication | null>(null)
const loadError = ref<string | null>(null)
const theme = ref<PlayerOptions['theme']>('light')
const copied = ref(false)
const form = useForm()

const path = computed(() => `/api/stations/${props.station.slug}/programme/publication`)
const code = computed(() => (data.value ? scheduleEmbedCode(data.value.url, props.station.name, theme.value) : ''))

async function load(): Promise<void> {
  loadError.value = null
  try {
    data.value = await api<Publication>('GET', path.value)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function publish(value: boolean): Promise<void> {
  if (!value) {
    const ok = await confirmAction({
      title: 'Sendeplan für Hörer abschalten?',
      lines: ['Webseiten, die den Plan eingebunden haben, zeigen danach nur den Hinweis, dass er gerade nicht öffentlich ist.'],
      confirmLabel: 'Abschalten',
      tone: 'danger',
    })
    if (!ok) return
  }
  const result = await form.run(() => api<Publication>('PATCH', path.value, { public: value }))
  if (result) data.value = result
}

async function copyCode(): Promise<void> {
  try {
    await navigator.clipboard.writeText(code.value)
    copied.value = true
    setTimeout(() => { copied.value = false }, 1500)
  } catch {
    // Ohne Freigabe der Zwischenablage bleibt der Code im Feld markierbar.
  }
}

onMounted(load)
</script>

<template>
  <section class="bc-panel__body rp-tab-part rp-stack" aria-labelledby="publication-title">
    <h3 id="publication-title" class="rp-subtitle">Sendeplan für Hörer</h3>
    <ErrorAlert title="Freigabe nicht geladen" :message="loadError" />
    <template v-if="data">
      <p class="rp-hint">
        Zum Einbinden in deine Webseite: Sendungen ab heute für {{ data.days === 1 ? 'einen Tag' : `${data.days} Tage` }}, mit Zeit, Name und Beschreibung. Die
        laufende Sendung ist hervorgehoben. Notizen zu Ausnahmen bleiben intern.
      </p>
      <ErrorAlert title="Nicht gespeichert" :message="form.error.value" />
      <div class="bc-formgrid">
        <span id="schedule-public-label" class="bc-formgrid__label">Öffentlich zeigen</span>
        <SwitchField :model-value="data.public" label="Sendeplan öffentlich zeigen" aria-labelledby="schedule-public-label" data-testid="schedule-public" :disabled="!manage || form.busy.value" @update:model-value="publish" />
        <template v-if="data.public">
          <label for="schedule-theme">Hell oder dunkel</label>
          <select id="schedule-theme" v-model="theme" class="bc-input">
            <option v-for="(label, key) in themeLabels" :key="key" :value="key">{{ label }}</option>
          </select>
        </template>
      </div>
      <p v-if="data.public && empty" class="rp-hint">Noch steht keine Sendung im Plan. Hörer sehen leere Tage, bis du oben die erste anlegst.</p>
      <div v-if="data.public" class="rp-embed">
        <div class="rp-embed__variant">
          <div class="rp-embed__head">
            <h4 class="rp-embed__title">Code für deine Webseite</h4>
            <button class="bc-button bc-button--secondary" type="button" data-testid="schedule-copy" @click="copyCode">{{ copied ? 'Kopiert' : 'Code kopieren' }}</button>
          </div>
          <p class="rp-hint">Passe die Höhe im Code an deine Seite an. <a :href="`${data.url}?theme=${theme}`" target="_blank" rel="noopener" data-testid="schedule-link">Sendeplan ansehen</a></p>
          <textarea class="bc-textarea rp-mono rp-embed__code" readonly rows="3" aria-label="Code für deine Webseite" :value="code" data-testid="schedule-code" @focus="($event.target as HTMLTextAreaElement).select()"></textarea>
        </div>
        <div class="rp-embed__variant">
          <h4 class="rp-embed__title">Daten für eigene Darstellungen (JSON)</h4>
          <CopyField :value="data.json_url" label="Adresse des Sendeplans als JSON" />
        </div>
      </div>
    </template>
  </section>
</template>
