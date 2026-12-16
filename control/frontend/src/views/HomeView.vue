<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { session } from '@/session'
import type { StationSummary } from '@/types'

const stations = ref<StationSummary[] | null>(null)
const error = ref<string | null>(null)
const streams = computed(() => (stations.value ?? []).reduce((sum, s) => sum + s.streams, 0))
const active = computed(() => (stations.value ?? []).filter((s) => s.enabled).length)

onMounted(async () => {
  try {
    stations.value = (await api<{ stations: StationSummary[] }>('GET', '/api/stations')).stations
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <PageTitle title="Übersicht" :lead="`Moin ${session.user?.name ?? ''}. Hier siehst du deine Sender und ihre Streams auf einen Blick.`" />
  <ErrorAlert :message="error" />
  <div v-if="stations" class="bc-kpis">
    <div class="bc-kpi"><p class="bc-kpi__value">{{ stations.length }}</p><p class="bc-kpi__label">Sender</p></div>
    <div class="bc-kpi"><p class="bc-kpi__value">{{ active }}</p><p class="bc-kpi__label">Sender eingeschaltet</p></div>
    <div class="bc-kpi"><p class="bc-kpi__value">{{ streams }}</p><p class="bc-kpi__label">Streams aktiv</p></div>
  </div>
  <section class="bc-panel">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Sender</h2>
      <RouterLink v-if="session.user?.is_operator" class="bc-button" to="/stations?new=1">Neuer Sender</RouterLink>
    </div>
    <p v-if="!stations && !error" class="rp-loading bc-panel__body">Lade Sender …</p>
    <p v-else-if="stations && stations.length === 0" class="rp-empty">
      Noch kein Sender angelegt.{{ session.user?.is_operator ? ' Leg den ersten über „Neuer Sender“ an.' : ' Der Betreiber schaltet dich frei, sobald dein Sender läuft.' }}
    </p>
    <div v-else-if="stations" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Sender</th><th class="bc-hide-narrow">Zustand</th><th class="bc-num bc-hide-narrow">Streams</th></tr></thead>
        <tbody>
          <tr v-for="station in stations" :key="station.slug">
            <td>
              <RouterLink class="bc-row-title" :to="`/stations/${station.slug}`">{{ station.name }}</RouterLink>
              <span class="bc-row-sub">{{ station.slug }}<span class="bc-only-narrow"> · {{ station.enabled ? 'eingeschaltet' : 'ausgeschaltet' }} · {{ station.streams }} Streams</span></span>
            </td>
            <td class="bc-hide-narrow"><StatusIcon :state="station.enabled ? 'ok' : 'off'" :label="station.enabled ? 'eingeschaltet' : 'ausgeschaltet'" show-label /></td>
            <td class="bc-num bc-hide-narrow">{{ station.streams }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
