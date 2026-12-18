<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StatusIcon from '@/components/StatusIcon.vue'
import { api } from '@/api'
import { RETRY_SECONDS, startPolling } from '@/lib/polling'
import type { LiveResponse, StationDetail, State } from '@/types'

/**
 * Einrichtungsliste über den Reitern: führt nach dem Anlegen eines Senders durch die Schritte, bis Hörer ihn hören.
 * Verbindung und Ersatzprogramm erkennt die Liste selbst; das Weitergeben der Hörer-Adressen hakt man ab.
 * Abgehakt und ausgeblendet bleibt je Sender im Browser gespeichert.
 */
const props = defineProps<{ station: StationDetail }>()

interface Step { key: string; title: string; text: string; state: State; status: string; done: boolean; to: string; action: string }

const storageKey = (name: string): string => `rp.setup.${props.station.slug}.${name}`
const read = (name: string): boolean => {
  try { return localStorage.getItem(storageKey(name)) === '1' } catch { return false }
}
const write = (name: string, value: boolean): void => {
  try { if (value) localStorage.setItem(storageKey(name), '1'); else localStorage.removeItem(storageKey(name)) } catch { /* privater Modus: nur bis zum Neuladen */ }
}

const live = ref<LiveResponse | null>(null)
const liveFailed = ref(false)
const addressesShared = ref(read('addresses'))
const hidden = ref(read('hidden'))
let stopPolling: (() => void) | undefined

async function load(): Promise<number> {
  try {
    live.value = await api<LiveResponse>('GET', `/api/stations/${props.station.slug}/live`)
    liveFailed.value = false
  } catch {
    liveFailed.value = true
  }

  return live.value?.refresh_seconds ?? RETRY_SECONDS
}

onMounted(() => { if (!hidden.value) stopPolling = startPolling(load) })
onBeforeUnmount(() => stopPolling?.())

const base = computed(() => `/stations/${props.station.slug}`)
const connected = computed(() => live.value?.live?.source_connected === true)

const steps = computed<Step[]>(() => {
  const push = props.station.source_mode === 'push'
  const connection: Step = {
    key: 'connect',
    title: push ? 'Sendeprogramm verbinden' : 'Stream zum Abholen eintragen',
    text: push
      ? 'Trag Server, Port und Passwort aus dem Reiter „Zuspielung“ in deinem Sendeprogramm ein und starte die Sendung. Der Haken kommt von selbst, sobald das Programm ankommt.'
      : 'Trag im Reiter „Zuspielung“ die Adresse des Streams ein, den die Plattform abholen soll. Der Haken kommt von selbst, sobald das Programm ankommt.',
    state: connected.value ? 'ok' : live.value?.live ? 'warn' : 'off',
    status: connected.value ? 'Programm kommt an' : live.value?.live ? 'Wartet auf das Programm' : liveFailed.value ? 'Zustand gerade nicht abrufbar' : 'Noch nichts angekommen',
    done: connected.value,
    to: `${base.value}/source`,
    action: 'Zur Zuspielung',
  }
  const fallback: Step = {
    key: 'fallback',
    title: 'Ersatzprogramm hochladen (empfohlen)',
    text: 'Eine Audiodatei, etwa Senderkennung mit Musik. Sie läuft, wenn das Sendeprogramm ausfällt; ohne sie hören die Hörer dann Stille.',
    state: props.station.fallback ? 'ok' : 'off',
    status: props.station.fallback ? `Hinterlegt: ${props.station.fallback.name}` : 'Noch keine Datei',
    done: !!props.station.fallback,
    to: `${base.value}/source`,
    action: 'Datei hochladen',
  }
  const addresses: Step = {
    key: 'addresses',
    title: 'Hörer-Adressen weitergeben',
    text: 'Im Reiter „Hörer-Streams“ stehen die Adressen für Website, App, Player und Verzeichnisse wie radio.de. Kopier sie dorthin und hake den Schritt dann ab.',
    state: addressesShared.value ? 'ok' : 'off',
    status: addressesShared.value ? 'Erledigt' : 'Offen',
    done: addressesShared.value,
    to: `${base.value}/streams`,
    action: 'Zu den Hörer-Streams',
  }

  return [connection, fallback, addresses]
})

const doneCount = computed(() => steps.value.filter((s) => s.done).length)
const allDone = computed(() => doneCount.value === steps.value.length)

function toggleAddresses(): void {
  addressesShared.value = !addressesShared.value
  write('addresses', addressesShared.value)
}

function hide(): void {
  hidden.value = true
  write('hidden', true)
  stopPolling?.()
}
</script>

<template>
  <section v-if="!hidden" class="bc-panel rp-setup" aria-labelledby="setup-title" data-testid="setup-checklist">
    <div class="bc-panel__head">
      <h2 id="setup-title" class="bc-panel__title">{{ allDone ? 'Einrichtung abgeschlossen' : 'Einrichtung' }}</h2>
      <p class="rp-setup__count" role="status">{{ doneCount }} von {{ steps.length }} erledigt</p>
    </div>
    <ol class="rp-setup__steps">
      <li v-for="(step, index) in steps" :key="step.key" class="rp-setup__step" :class="{ 'rp-setup__step--done': step.done }" :data-testid="`setup-${step.key}`">
        <span class="rp-setup__number" aria-hidden="true">{{ index + 1 }}</span>
        <div class="rp-setup__body">
          <h3 class="rp-setup__title">{{ step.title }}</h3>
          <p v-if="!step.done" class="rp-setup__text">{{ step.text }}</p>
          <p class="rp-setup__status"><StatusIcon :state="step.state" :label="step.status" show-label /></p>
        </div>
        <div class="rp-setup__actions">
          <RouterLink v-if="!step.done" class="bc-button bc-button--secondary" :to="step.to">{{ step.action }}</RouterLink>
          <button v-if="step.key === 'addresses'" class="bc-button bc-button--secondary" type="button" :aria-pressed="addressesShared" @click="toggleAddresses">
            {{ addressesShared ? 'Wieder öffnen' : 'Abhaken' }}
          </button>
        </div>
      </li>
    </ol>
    <div class="bc-panel__foot">
      <button class="bc-button bc-button--secondary" type="button" @click="hide">{{ allDone ? 'Liste schließen' : 'Liste ausblenden' }}</button>
    </div>
  </section>
</template>
