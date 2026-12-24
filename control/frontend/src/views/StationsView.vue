<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { loadSession, session } from '@/session'
import { useForm } from '@/lib/useForm'
import { useFormFocus } from '@/lib/formFocus'
import type { StationDetail, StationSummary } from '@/types'

const route = useRoute()
const router = useRouter()
const stations = ref<StationSummary[] | null>(null)
const loadError = ref<string | null>(null)
const showCreate = ref(route.query.new === '1')
const slug = ref('')
const name = ref('')
const { busy, error, fields, run } = useForm()
const createForm = ref<HTMLElement | null>(null)
const createButton = ref<HTMLElement | null>(null)
useFormFocus(() => showCreate.value, createForm, createButton)

async function load(): Promise<void> {
  try {
    stations.value = (await api<{ stations: StationSummary[] }>('GET', '/api/stations')).stations
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

function suggestSlug(): void {
  if (slug.value !== '') return
  slug.value = name.value
    .toLowerCase()
    .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 40)
}

async function create(): Promise<void> {
  const station = await run(() => api<StationDetail>('POST', '/api/stations', { slug: slug.value, name: name.value }))
  if (!station) return
  await loadSession(true)
  // Die Senderseite zeigt die Einrichtungsliste; der erste Schritt führt zur Zuspielung.
  await router.push(`/stations/${station.slug}`)
}

onMounted(load)
</script>

<template>
  <PageTitle title="Sender" lead="Ein Sender nimmt das Programm deines Sendeprogramms an und macht daraus die Streams für die Hörer." />
  <ErrorAlert :message="loadError" />

  <section v-if="session.user?.is_operator && showCreate" class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Neuer Sender</h2></div>
    <p class="bc-panel__body rp-hint" style="padding-bottom: 0">Die Hörer-Streams legt die Plattform aus den Stream-Formaten von selbst an. Danach führt dich eine Liste durch die Einrichtung.</p>
    <form ref="createForm" @submit.prevent="create">
      <div class="bc-panel__body">
        <ErrorAlert title="Sender nicht angelegt" :message="error" />
        <div class="bc-formgrid">
          <label for="station-name">Name</label>
          <input id="station-name" v-model="name" class="bc-input" required maxlength="80" :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'station-name')" @blur="suggestSlug" />
          <FieldError for-id="station-name" :message="fields.name" />
          <label for="station-slug">Adresskürzel</label>
          <div>
            <input id="station-slug" v-model="slug" class="bc-input rp-mono" required maxlength="40" :aria-invalid="!!fields.slug" :aria-describedby="describedBy(fields.slug, 'station-slug', 'station-slug-hint')" />
            <FieldError for-id="station-slug" :message="fields.slug" />
            <p id="station-slug-hint" class="rp-hint">Steht in jeder Hörer-Adresse, zum Beispiel …/{{ slug || 'visador' }}/mp3. Kleinbuchstaben, Ziffern und Bindestriche.</p>
          </div>
        </div>
      </div>
      <div class="bc-panel__foot">
        <button class="bc-button bc-button--secondary" type="button" @click="showCreate = false">Abbrechen</button>
        <button class="bc-button" type="submit" :disabled="busy">Sender anlegen</button>
      </div>
    </form>
  </section>

  <section class="bc-panel">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Alle Sender</h2>
      <button v-if="session.user?.is_operator && !showCreate" ref="createButton" class="bc-button" type="button" @click="showCreate = true">Neuer Sender</button>
    </div>
    <p v-if="!stations && !loadError" class="rp-loading bc-panel__body">Lade Sender …</p>
    <p v-else-if="stations && stations.length === 0" class="rp-empty">
      {{ session.user?.is_operator ? 'Noch kein Sender angelegt. Mit „Neuer Sender“ legst du den ersten an.' : 'Dir ist noch kein Sender zugeordnet. Der Betreiber schaltet dich frei, sobald dein Sender läuft.' }}
    </p>
    <div v-else-if="stations" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Sender</th><th class="bc-hide-narrow">Zuspielung</th><th class="bc-hide-narrow">Zustand</th><th class="bc-num bc-hide-narrow">Streams</th></tr></thead>
        <tbody>
          <tr v-for="station in stations" :key="station.slug">
            <td>
              <RouterLink class="bc-row-title" :to="`/stations/${station.slug}`">{{ station.name }}</RouterLink>
              <span class="bc-row-sub">{{ station.slug }}<span class="bc-only-narrow"> · {{ station.source_mode === 'push' ? 'Sendeprogramm verbindet sich' : 'Plattform holt den Stream' }} · {{ station.enabled ? 'eingeschaltet' : 'ausgeschaltet' }}</span></span>
            </td>
            <td class="bc-hide-narrow">{{ station.source_mode === 'push' ? 'Sendeprogramm verbindet sich' : 'Plattform holt den Stream' }}</td>
            <td class="bc-hide-narrow"><StatusIcon :state="station.enabled ? 'ok' : 'off'" :label="station.enabled ? 'eingeschaltet' : 'ausgeschaltet'" show-label /></td>
            <td class="bc-num bc-hide-narrow">{{ station.streams }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
