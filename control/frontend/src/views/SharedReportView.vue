<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { FileText } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import ReportDocument from '@/components/ReportDocument.vue'
import { api, apiBlob, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { INCOMPLETE_LINK, linkToken, linkTokenHeaders } from '@/lib/linkToken'
import type { MediaReportData } from '@/lib/reports'

/**
 * Öffentliche Mediadaten über einen Freigabelink: ohne Anmeldung, ohne Navigation der Plattform. Das Token steht im
 * Fragment der Adresse und geht als Kopfzeile an die API; PDF und Logo lädt die Seite deshalb selbst.
 */
const route = useRoute()
const report = ref<MediaReportData | null>(null)
const error = ref<string | null>(null)
const pdfError = ref<string | null>(null)
const pdfBusy = ref(false)
const logoUrl = ref<string | null>(null)
const token = linkToken(route)

onMounted(async () => {
  if (!token) {
    error.value = INCOMPLETE_LINK
    return
  }
  try {
    report.value = await api<MediaReportData>('GET', '/api/shared', undefined, { allowUnauthorized: true, headers: linkTokenHeaders(token) })
    document.title = `Mediadaten ${report.value.station.name} · ${report.value.period_label}`
  } catch (e) {
    error.value = errorMessage(e)
    return
  }
  if (report.value.logo_url) {
    // Ohne Logo bleibt der Bericht vollständig; ein Fehler hier ist keine Meldung wert.
    try {
      logoUrl.value = URL.createObjectURL(await apiBlob(report.value.logo_url, linkTokenHeaders(token)))
    } catch {
      logoUrl.value = null
    }
  }
})

onBeforeUnmount(() => {
  if (logoUrl.value) URL.revokeObjectURL(logoUrl.value)
})

async function downloadPdf(): Promise<void> {
  if (!report.value || !token || pdfBusy.value) return
  pdfBusy.value = true
  pdfError.value = null
  try {
    const url = URL.createObjectURL(await apiBlob(report.value.pdf_url, linkTokenHeaders(token)))
    const link = document.createElement('a')
    link.href = url
    link.download = `Mediadaten ${report.value.station.name} ${report.value.period_label}.pdf`
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (e) {
    pdfError.value = errorMessage(e)
  } finally {
    pdfBusy.value = false
  }
}
</script>

<template>
  <div class="bc-brandbar" aria-hidden="true"></div>
  <main id="content" class="rp-shared">
    <h1 class="bc-sr">Mediadaten</h1>
    <ErrorAlert v-if="error" title="Mediadaten nicht verfügbar" :message="error" />
    <p v-else-if="!report" class="rp-loading">Lade die Mediadaten …</p>
    <template v-else>
      <div class="rp-shared__bar">
        <p class="rp-muted">Freigegeben bis {{ formatDateTime(report.expires_at) }}</p>
        <button type="button" class="bc-button" data-testid="shared-pdf" :disabled="pdfBusy" @click="downloadPdf"><FileText aria-hidden="true" />Als PDF</button>
      </div>
      <ErrorAlert title="Das PDF ließ sich nicht laden" :message="pdfError" />
      <ReportDocument :report="report" :logo-url="logoUrl" />
    </template>
  </main>
</template>
