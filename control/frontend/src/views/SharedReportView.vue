<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { FileText } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import ReportDocument from '@/components/ReportDocument.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import type { MediaReportData } from '@/lib/reports'

/** Öffentliche Mediadaten über einen Freigabelink: ohne Anmeldung, ohne Navigation der Plattform. */
const route = useRoute()
const report = ref<MediaReportData | null>(null)
const error = ref<string | null>(null)

onMounted(async () => {
  const token = String(route.params.token)
  if (!/^[a-f0-9]{64}$/.test(token)) {
    error.value = 'Dieser Link ist unvollständig. Prüf, ob er ganz kopiert ist, oder frag beim Sender nach einem neuen Link.'
    return
  }
  try {
    report.value = await api<MediaReportData>('GET', `/api/shared/${token}`, undefined, { allowUnauthorized: true })
    document.title = `Mediadaten ${report.value.station.name} · ${report.value.period_label}`
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <div class="bc-brandbar" aria-hidden="true"></div>
  <main id="content" class="rp-shared">
    <ErrorAlert v-if="error" title="Mediadaten nicht verfügbar" :message="error" />
    <p v-else-if="!report" class="rp-loading">Lade die Mediadaten …</p>
    <template v-else>
      <div class="rp-shared__bar">
        <p class="rp-muted">Freigegeben bis {{ formatDateTime(report.expires_at) }}</p>
        <a class="bc-button" :href="report.pdf_url" target="_blank" rel="noopener"><FileText aria-hidden="true" />Als PDF</a>
      </div>
      <ReportDocument :report="report" :logo-url="report.logo_url" />
    </template>
  </main>
</template>
