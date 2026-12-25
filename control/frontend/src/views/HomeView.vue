<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import CoverThumb from '@/components/CoverThumb.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import IngestPanel from '@/components/IngestPanel.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { alertText, sortStations, stateLabel, summaryLine, useOverview } from '@/lib/overview'
import { session } from '@/session'

const overview = useOverview()
const stations = computed(() => (overview.data ? sortStations(overview.data.stations) : null))
const totals = computed(() => overview.data?.totals ?? null)
const lead = computed(() => `Moin ${session.user?.name ?? ''}. ${stations.value ? summaryLine(stations.value) : 'Der Stand deiner Sender wird geladen.'}`)

const number = new Intl.NumberFormat('de-DE')
const clock = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
const fetched = computed(() => (overview.fetchedAt ? clock.format(new Date(overview.fetchedAt)) : null))

function listeners(value: number | null): string {
  return value === null ? '–' : number.format(value)
}
</script>

<template>
  <PageTitle title="Übersicht" :lead="lead" />
  <ErrorAlert title="Der Leitstand ist nicht aktuell" :message="overview.error" />

  <div v-if="totals" class="bc-kpis">
    <div class="bc-kpi"><p class="bc-kpi__value" data-testid="kpi-listeners">{{ number.format(totals.listeners) }}</p><p class="bc-kpi__label">Hörer jetzt</p></div>
    <div :class="['bc-kpi', { 'rp-kpi--bad': totals.disturbed > 0 }]">
      <p class="bc-kpi__value" data-testid="kpi-disturbed">{{ totals.disturbed }}</p><p class="bc-kpi__label">Sender mit Störung</p>
    </div>
    <div class="bc-kpi"><p class="bc-kpi__value">{{ totals.enabled }}</p><p class="bc-kpi__label">von {{ totals.stations }} Sendern eingeschaltet</p></div>
  </div>

  <section class="bc-panel">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Sender</h2>
      <RouterLink v-if="session.user?.is_operator" class="bc-button" to="/stations?new=1">Neuer Sender</RouterLink>
    </div>
    <p v-if="!stations && !overview.error" class="rp-loading bc-panel__body">Lade den Stand der Sender …</p>
    <p v-else-if="stations && stations.length === 0" class="rp-empty">
      Noch kein Sender angelegt.{{ session.user?.is_operator ? ' Leg den ersten über „Neuer Sender“ an.' : ' Der Betreiber schaltet dich frei, sobald dein Sender läuft.' }}
    </p>
    <template v-else-if="stations">
      <div class="bc-table-wrap">
        <table class="bc-table" data-testid="overview-table">
          <thead>
            <tr>
              <th>Sender</th>
              <th class="bc-hide-narrow">Zustand</th>
              <th class="bc-num bc-hide-narrow">Hörer</th>
              <th class="bc-hide-narrow">Läuft gerade</th>
              <th class="bc-hide-narrow">Letzter Alarm</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="station in stations" :key="station.slug" :class="{ 'rp-row--bad': station.state === 'error' }" :data-state="station.state">
              <td>
                <RouterLink class="bc-row-title" :to="`/stations/${station.slug}`">{{ station.name }}</RouterLink>
                <span class="bc-row-sub">
                  <span class="bc-hide-narrow">{{ station.slug }}</span>
                  <span class="bc-only-narrow">
                    <StatusIcon :state="station.state" :label="stateLabel(station)" show-label /><template v-if="station.listeners_total !== null"> · {{ listeners(station.listeners_total) }} Hörer</template>
                  </span>
                </span>
              </td>
              <td class="bc-hide-narrow"><StatusIcon :state="station.state" :label="stateLabel(station)" show-label /></td>
              <td class="bc-num bc-hide-narrow">{{ listeners(station.listeners_total) }}</td>
              <td class="bc-hide-narrow">
                <span v-if="station.current_title" class="rp-playing"><CoverThumb :url="station.current_cover_url" /><span class="rp-title">{{ station.current_title }}</span></span>
                <template v-else>–</template>
              </td>
              <td class="bc-hide-narrow">{{ alertText(station.last_alert) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="fetched && overview.data" class="rp-hint rp-overview-stand" data-testid="overview-stand">
        Stand {{ fetched }} Uhr, neu alle {{ overview.data.refresh_seconds }} Sekunden.
      </p>
    </template>
  </section>

  <IngestPanel v-if="overview.data?.ingest" :ingest="overview.data.ingest" />

  <section v-if="overview.data?.recording" class="bc-panel" data-testid="overview-recording">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Mitschnitt des Programms</h2>
      <StatusIcon :state="overview.data.recording.state" :label="overview.data.recording.label" show-label />
    </div>
    <p class="bc-panel__body rp-overview-text">{{ overview.data.recording.message }}</p>
  </section>

  <section v-if="overview.data?.backup" class="bc-panel" data-testid="overview-backup">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Sicherung auf einem anderen Server</h2>
      <StatusIcon :state="overview.data.backup.state" :label="overview.data.backup.label" show-label />
    </div>
    <p class="bc-panel__body rp-overview-text">{{ overview.data.backup.message }}</p>
  </section>
</template>
