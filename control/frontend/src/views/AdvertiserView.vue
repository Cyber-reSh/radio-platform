<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { FileText } from '@lucide/vue'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { periodLabel } from '@/lib/reports'

interface ReportStation { slug: string; name: string; periods: { period: string; version: number }[] }

const stations = ref<ReportStation[] | null>(null)
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    stations.value = (await api<{ stations: ReportStation[] }>('GET', '/api/reports/stations')).stations
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <PageTitle title="Mediadaten" lead="Abgeschlossene Monate der Sender, für die du freigeschaltet bist. Jede Zahl nennt, wie sie gezählt wird." />
  <ErrorAlert title="Mediadaten nicht geladen" :message="error" />
  <p v-if="!stations && !error" class="rp-loading">Lade die Mediadaten …</p>
  <p v-else-if="stations && stations.length === 0" class="rp-empty" data-testid="advertiser-empty">
    Du bist noch für keinen Sender freigeschaltet. Frag beim Sender nach einer Einladung.
  </p>
  <section v-for="station in stations ?? []" :key="station.slug" class="bc-panel" :aria-labelledby="`reports-${station.slug}`">
    <div class="bc-panel__head"><h2 :id="`reports-${station.slug}`" class="bc-panel__title">{{ station.name }}</h2></div>
    <p v-if="station.periods.length === 0" class="rp-empty bc-panel__body">Noch kein Monat abgeschlossen. Die ersten Mediadaten entstehen nach dem ersten vollen Monat.</p>
    <div v-else class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Monat</th><th class="bc-hide-narrow">Fassung</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="entry in station.periods" :key="entry.period">
            <td>
              <RouterLink class="bc-row-title" :to="`/reports/${station.slug}/${entry.period}`">{{ periodLabel(entry.period) }}</RouterLink>
              <span class="bc-row-sub bc-only-narrow">Fassung {{ entry.version }}</span>
            </td>
            <td class="bc-hide-narrow">{{ entry.version }}</td>
            <td>
              <div class="bc-row-actions">
                <a class="bc-button bc-button--icon bc-button--secondary" :href="`/api/stations/${station.slug}/reports/${entry.period}/report.pdf`" target="_blank" rel="noopener" :title="`PDF ${periodLabel(entry.period)}`">
                  <FileText aria-hidden="true" /><span class="bc-sr">PDF {{ periodLabel(entry.period) }}</span>
                </a>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
