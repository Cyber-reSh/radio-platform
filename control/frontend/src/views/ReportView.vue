<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { FileText } from '@lucide/vue'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import ReportDocument from '@/components/ReportDocument.vue'
import { api, errorMessage } from '@/api'
import { pageCrumbs } from '@/lib/crumbs'
import { periodLabel, type MediaReportData } from '@/lib/reports'

const route = useRoute()
const report = ref<MediaReportData | null>(null)
const error = ref<string | null>(null)
const slug = computed(() => String(route.params.slug))
const period = computed(() => String(route.params.period))
const version = computed(() => (route.query.version ? `?version=${Number(route.query.version)}` : ''))

async function load(): Promise<void> {
  report.value = null
  error.value = null
  pageCrumbs.value = [{ label: 'Mediadaten', to: '/reports' }, { label: periodLabel(period.value) }]
  try {
    report.value = await api<MediaReportData>('GET', `/api/stations/${slug.value}/reports/${period.value}${version.value}`)
    pageCrumbs.value = [{ label: 'Mediadaten', to: '/reports' }, { label: report.value.station.name }, { label: report.value.period_label }]
    document.title = `Mediadaten ${report.value.station.name} · ${report.value.period_label}`
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch([slug, period, version], load, { immediate: true })
</script>

<template>
  <PageTitle :title="report ? `${report.station.name} · ${report.period_label}` : 'Mediadaten'">
    <p v-if="report" class="rp-actions">
      <a class="bc-button" :href="report.pdf_url" target="_blank" rel="noopener"><FileText aria-hidden="true" />Als PDF</a>
    </p>
  </PageTitle>
  <template v-if="error">
    <ErrorAlert title="Mediadaten nicht geladen" :message="error" />
    <p><RouterLink class="bc-button bc-button--secondary" to="/reports">Zur Übersicht der Mediadaten</RouterLink></p>
  </template>
  <p v-else-if="!report" class="rp-loading">Lade die Mediadaten …</p>
  <ReportDocument v-else :report="report" :logo-url="report.logo_url" />
</template>
