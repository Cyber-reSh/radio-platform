<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { FileText, ImageUp, LinkOff, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import CopyField from '@/components/CopyField.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import FieldError from '@/components/FieldError.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { session } from '@/session'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { periodLabel, type Branding, type ReportShare, type ReportVersionSummary } from '@/lib/reports'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const versions = ref<ReportVersionSummary[] | null>(null)
const closedUntil = ref<string | null>(null)
const shares = ref<ReportShare[]>([])
const branding = ref<Branding | null>(null)
const error = ref<string | null>(null)
const color = ref('')
const shareForm = ref({ period: '', days: '', label: '' })
const created = ref<ReportShare | null>(null)
const share = useForm()
const brand = useForm()
const logo = useForm()
const recount = useForm()
const recountForm = ref({ period: '', reason: '', recount: true })
/** Zähler gegen den Browser-Zwischenspeicher, damit ein neues Logo sofort erscheint. */
const logoVersion = ref(0)

const base = computed(() => `/api/stations/${props.station.slug}`)
const periods = computed(() => [...new Set((versions.value ?? []).map((v) => v.period))])
const byPeriod = computed(() => periods.value.map((period) => ({
  period,
  versions: (versions.value ?? []).filter((v) => v.period === period).sort((a, b) => b.version - a.version),
})))
const maxKb = computed(() => Math.round((branding.value?.logo_max_bytes ?? 0) / 1024))

async function load(): Promise<void> {
  error.value = null
  try {
    const [list, shareList, brandingData] = await Promise.all([
      api<{ closed_until: string | null; versions: ReportVersionSummary[] }>('GET', `${base.value}/stats/versions`),
      api<{ shares: ReportShare[] }>('GET', `${base.value}/shares`),
      api<Branding>('GET', `${base.value}/branding`),
    ])
    versions.value = list.versions
    closedUntil.value = list.closed_until
    shares.value = shareList.shares
    branding.value = brandingData
    color.value = brandingData.brand_color ?? brandingData.default_brand_color
    shareForm.value.period ||= periods.value[0] ?? ''
    recountForm.value.period ||= periods.value[0] ?? ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function saveColor(useDefault = false): Promise<void> {
  const result = await brand.run(() => api<Branding>('PUT', `${base.value}/branding`, { brand_color: useDefault ? null : color.value }))
  if (result) {
    branding.value = result
    color.value = result.brand_color ?? result.default_brand_color
  }
}

async function upload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  const data = new FormData()
  data.append('logo', file)
  const result = await logo.run(() => api<Branding>('POST', `${base.value}/logo`, data))
  input.value = ''
  if (result) {
    branding.value = result
    logoVersion.value++
  }
}

async function removeLogo(): Promise<void> {
  const ok = await confirmAction({ title: 'Logo entfernen?', lines: ['Mediadaten und PDF zeigen danach nur den Namen des Senders. Du kannst jederzeit ein neues Logo hochladen.'], confirmLabel: 'Logo entfernen', tone: 'danger' })
  if (!ok) return
  const result = await logo.run(() => api<Branding>('DELETE', `${base.value}/logo`))
  if (result) branding.value = result
}

async function createShare(): Promise<void> {
  created.value = null
  const body: Record<string, unknown> = {}
  if (shareForm.value.days) body.days = Number(shareForm.value.days)
  if (shareForm.value.label.trim()) body.label = shareForm.value.label.trim()
  const result = await share.run(() => api<ReportShare>('POST', `${base.value}/reports/${shareForm.value.period}/shares`, body))
  if (!result) return
  created.value = result
  shareForm.value.label = ''
  await load()
}

async function revoke(item: ReportShare): Promise<void> {
  const ok = await confirmAction({
    title: 'Freigabe zurückziehen?',
    lines: [`Der Link${item.label ? ` für ${item.label}` : ''} zeigt danach nur noch den Hinweis, dass die Freigabe zurückgezogen wurde.`],
    confirmLabel: 'Freigabe zurückziehen',
    tone: 'danger',
  })
  if (!ok) return
  try {
    await api('DELETE', `${base.value}/shares/${item.id}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
  if (created.value?.id === item.id) created.value = null
  await load()
}

async function newVersion(): Promise<void> {
  const result = await recount.run(() => api<unknown>('POST', `/api/operator/stats/${props.station.slug}/${recountForm.value.period}/versions`, {
    reason: recountForm.value.reason, recount: recountForm.value.recount,
  }))
  if (result === undefined && recount.error.value) return
  recountForm.value.reason = ''
  await load()
}

function shareState(item: ReportShare): { state: 'ok' | 'off'; label: string } {
  if (item.revoked_at) return { state: 'off', label: `Zurückgezogen am ${formatDateTime(item.revoked_at)}` }
  if (!item.active) return { state: 'off', label: `Abgelaufen am ${formatDateTime(item.expires_at)}` }
  return { state: 'ok', label: `Gültig bis ${formatDateTime(item.expires_at)}` }
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body">
    <ErrorAlert title="Mediadaten nicht geladen" :message="error" />
    <h3 class="rp-subtitle">Abgeschlossene Monate</h3>
    <p class="rp-hint">
      Ein Monat wird nach seinem Ende abgeschlossen und als Fassung eingefroren{{ closedUntil ? `; abgeschlossen ist bis ${periodLabel(closedUntil)}` : '' }}.
      Werbekunden sehen nur Fassungen, nie Live-Daten.
    </p>
  </div>
  <p v-if="!versions && !error" class="rp-loading bc-panel__body">Lade die Fassungen …</p>
  <p v-else-if="versions && versions.length === 0" class="rp-empty bc-panel__body" data-testid="reports-empty">
    Noch kein Monat abgeschlossen. Die ersten Mediadaten entstehen nach dem ersten vollen Monat mit Hörern.
  </p>
  <div v-else-if="versions" class="bc-table-wrap">
    <table class="bc-table">
      <thead><tr><th>Monat</th><th class="bc-hide-narrow">Fassung</th><th class="bc-hide-narrow">Stand</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
      <tbody>
        <tr v-for="entry in byPeriod" :key="entry.period" :data-testid="`period-${entry.period}`">
          <td>
            <span class="bc-row-title">{{ periodLabel(entry.period) }}</span>
            <span class="bc-row-sub">
              <span class="bc-only-narrow">Fassung {{ entry.versions[0]!.version }} · </span>{{ formatDateTime(entry.versions[0]!.created_at) }}
              <template v-if="entry.versions[0]!.reason"> · {{ entry.versions[0]!.reason }}</template>
              <template v-if="entry.versions.length > 1"> · ältere Fassungen: {{ entry.versions.slice(1).map((v) => v.version).join(', ') }}</template>
            </span>
          </td>
          <td class="bc-hide-narrow">{{ entry.versions[0]!.version }}</td>
          <td class="bc-hide-narrow">
            <StatusIcon v-if="entry.versions[0]!.late_data" state="warn" label="Nach dem Abschluss kamen noch Daten an. Der Betrieb kann eine neue Fassung anlegen." show-label />
            <StatusIcon v-else state="ok" label="Abgeschlossen" show-label />
          </td>
          <td>
            <div class="bc-row-actions">
              <RouterLink class="bc-button bc-button--secondary" :to="`/reports/${station.slug}/${entry.period}`">Ansehen</RouterLink>
              <a class="bc-button bc-button--icon bc-button--secondary" :href="`${base}/reports/${entry.period}/report.pdf`" target="_blank" rel="noopener" :title="`PDF ${periodLabel(entry.period)}`">
                <FileText aria-hidden="true" /><span class="bc-sr">PDF {{ periodLabel(entry.period) }}</span>
              </a>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <section class="bc-panel__body rp-tab-part" aria-labelledby="shares-title">
    <h3 id="shares-title" class="rp-subtitle">Freigabelinks für Werbekunden</h3>
    <p class="rp-hint">Ein Link zeigt die Mediadaten eines Monats ohne Anmeldung, bis er abläuft oder du ihn zurückziehst. Er zeigt immer die aktuelle Fassung.</p>
    <div v-if="created?.url" class="bc-alert bc-alert--ok" role="status" data-testid="share-created">
      <p class="bc-alert__title">Link angelegt</p>
      <p>Kopier den Link jetzt: Er wird nur dieses eine Mal angezeigt.</p>
      <CopyField :value="created.url" label="Freigabelink" />
    </div>
    <p v-if="shares.length === 0" class="rp-muted">Noch keine Freigabe angelegt.</p>
    <div v-else class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Freigabe</th><th class="bc-hide-narrow">Monat</th><th class="bc-hide-narrow">Zustand</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="item in shares" :key="item.id">
            <td>
              <span class="bc-row-title">{{ item.label ?? 'Ohne Bezeichnung' }}</span>
              <span class="bc-row-sub">angelegt von {{ item.created_by }} am {{ formatDateTime(item.created_at) }}<span class="bc-only-narrow"> · {{ periodLabel(item.period) }} · {{ shareState(item).label }}</span></span>
            </td>
            <td class="bc-hide-narrow">{{ periodLabel(item.period) }}</td>
            <td class="bc-hide-narrow"><StatusIcon :state="shareState(item).state" :label="shareState(item).label" show-label /></td>
            <td>
              <div v-if="manage && item.active" class="bc-row-actions">
                <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`Freigabe ${item.label ?? ''} zurückziehen`" @click="revoke(item)">
                  <LinkOff aria-hidden="true" /><span class="bc-sr">Freigabe {{ item.label ?? '' }} zurückziehen</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <form v-if="manage && periods.length" class="rp-inline-form" style="margin-top: 16px" @submit.prevent="createShare">
      <ErrorAlert title="Link nicht angelegt" :message="share.error.value" />
      <div>
        <label class="rp-label" for="share-period">Monat</label>
        <select id="share-period" v-model="shareForm.period" class="bc-select"><option v-for="p in periods" :key="p" :value="p">{{ periodLabel(p) }}</option></select>
      </div>
      <div>
        <label class="rp-label" for="share-label">Für wen (frei wählbar)</label>
        <input id="share-label" v-model="shareForm.label" class="bc-input" maxlength="200" placeholder="etwa Autohaus Muster" />
      </div>
      <div>
        <label class="rp-label" for="share-days">Gültig für Tage</label>
        <input id="share-days" v-model="shareForm.days" class="bc-input" type="number" min="1" inputmode="numeric" placeholder="Vorgabe" :aria-invalid="!!share.fields.value.days" :aria-describedby="describedBy(share.fields.value.days, 'share-days')" />
        <FieldError for-id="share-days" :message="share.fields.value.days" />
      </div>
      <button class="bc-button" type="submit" :disabled="share.busy.value">Link anlegen</button>
    </form>
  </section>

  <section v-if="manage && branding" class="bc-panel__body rp-tab-part" aria-labelledby="branding-title">
    <h3 id="branding-title" class="rp-subtitle">Logo und Farbe der Mediadaten</h3>
    <div class="rp-grid-2">
      <div>
        <p class="rp-label">Logo</p>
        <ErrorAlert title="Logo nicht gespeichert" :message="logo.error.value" />
        <p v-if="branding.logo_url" class="rp-brand-logo"><img :src="`${branding.logo_url}?v=${logoVersion}`" :alt="`Logo ${station.name}`" /></p>
        <p v-else class="rp-muted">Noch kein Logo. Mediadaten zeigen dann den Namen des Senders.</p>
        <div class="rp-actions">
          <label class="bc-button bc-button--secondary rp-upload">
            <ImageUp aria-hidden="true" />{{ branding.logo_url ? 'Anderes Logo hochladen' : 'Logo hochladen' }}
            <input class="bc-sr" type="file" accept="image/png,image/svg+xml,.png,.svg" :disabled="logo.busy.value" @change="upload" />
          </label>
          <button v-if="branding.logo_url" class="bc-button bc-button--icon bc-button--danger" type="button" title="Logo entfernen" @click="removeLogo"><Trash2 aria-hidden="true" /><span class="bc-sr">Logo entfernen</span></button>
        </div>
        <p class="rp-hint">PNG oder SVG bis {{ maxKb }} KB. Ein SVG darf keine Skripte und keine Verweise nach außen enthalten.</p>
      </div>
      <form @submit.prevent="saveColor()">
        <label class="rp-label" for="brand-color">Senderfarbe</label>
        <ErrorAlert title="Farbe nicht gespeichert" :message="brand.error.value" />
        <div class="rp-actions">
          <input id="brand-color" v-model="color" class="rp-color" type="color" />
          <input v-model="color" class="bc-input rp-mono" style="max-width: 9rem" aria-label="Senderfarbe als #rrggbb" pattern="#[0-9a-fA-F]{6}" />
          <button class="bc-button" type="submit" :disabled="brand.busy.value">Farbe speichern</button>
          <button v-if="branding.brand_color" class="bc-button bc-button--secondary" type="button" @click="saveColor(true)">Vorgabe nehmen</button>
        </div>
        <p class="rp-hint">Die Farbe trägt den Kopf der Mediadaten. Die Schrift darauf wird automatisch schwarz oder weiß, je nachdem, was besser lesbar ist.</p>
      </form>
    </div>
  </section>

  <section v-if="session.user?.is_operator && periods.length" class="bc-panel__body rp-tab-part" aria-labelledby="recount-title">
    <h3 id="recount-title" class="rp-subtitle">Neue Fassung anlegen (Betrieb)</h3>
    <p class="rp-hint">Die alte Fassung bleibt lesbar und wird als ersetzt markiert. Freigabelinks zeigen danach die neue.</p>
    <form class="rp-inline-form" @submit.prevent="newVersion">
      <ErrorAlert title="Fassung nicht angelegt" :message="recount.error.value" />
      <div>
        <label class="rp-label" for="recount-period">Monat</label>
        <select id="recount-period" v-model="recountForm.period" class="bc-select"><option v-for="p in periods" :key="p" :value="p">{{ periodLabel(p) }}</option></select>
      </div>
      <div>
        <label class="rp-label" for="recount-reason">Grund</label>
        <input id="recount-reason" v-model="recountForm.reason" class="bc-input" required minlength="5" maxlength="500" placeholder="etwa Nachlieferung des Zugriffsprotokolls" :aria-invalid="!!recount.fields.value.reason" :aria-describedby="describedBy(recount.fields.value.reason, 'recount-reason')" />
        <FieldError for-id="recount-reason" :message="recount.fields.value.reason" />
      </div>
      <label class="rp-actions"><input v-model="recountForm.recount" type="checkbox" /> nach den aktuellen Regeln neu zählen</label>
      <button class="bc-button" type="submit" :disabled="recount.busy.value">Fassung anlegen</button>
    </form>
  </section>
</template>
