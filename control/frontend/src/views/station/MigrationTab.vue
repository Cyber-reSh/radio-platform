<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { computed, onMounted, ref } from 'vue'
import { ExternalLink, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import type { MigrationItem, MigrationResponse, StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const data = ref<MigrationResponse | null>(null)
const loadError = ref<string | null>(null)
const message = ref<string | null>(null)
const empty = () => ({ label: '', url: '', kind: 'website', note: '' })
const form = ref(empty())
const { busy, error, fields, run } = useForm()
const rowAction = useForm()
const progress = computed(() => (data.value ? `${data.value.summary.switched} von ${data.value.summary.total} umgestellt` : ''))
const percent = computed(() => (data.value && data.value.summary.total ? Math.round((data.value.summary.switched / data.value.summary.total) * 100) : 0))

async function load(): Promise<void> {
  loadError.value = null
  try {
    data.value = await api<MigrationResponse>('GET', `/api/stations/${props.station.slug}/migration-items`)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function create(): Promise<void> {
  message.value = null
  const body = { ...form.value, url: form.value.url || null, note: form.value.note || null }
  const result = await run(() => api<MigrationItem>('POST', `/api/stations/${props.station.slug}/migration-items`, body))
  if (!result) return
  message.value = `„${result.label}“ steht jetzt in der Umzugsliste.`
  form.value = empty()
  await load()
}

async function toggle(item: MigrationItem, switched: boolean): Promise<void> {
  const result = await rowAction.run(() => api<MigrationItem>('PATCH', `/api/stations/${props.station.slug}/migration-items/${item.id}`, { switched }))
  if (!result) return
  await load()
}

async function remove(item: MigrationItem): Promise<void> {
  const ok = await confirmAction({ title: 'Aus der Umzugsliste entfernen?', lines: [`„${item.label}“ verschwindet aus der Liste und zählt im Fortschritt nicht mehr mit.`], confirmLabel: 'Entfernen', tone: 'danger' })
  if (!ok) return
  const result = await rowAction.run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/migration-items/${item.id}`))
  if (!result) return
  message.value = result.message
  await load()
}

onMounted(load)
</script>

<template>
  <section class="bc-panel__body rp-stack" aria-labelledby="migration-title">
    <h3 id="migration-title" class="rp-section-title">Umzug</h3>
    <p class="rp-hint">
      Hier steht jede Stelle, an der die alten Stream-Adressen des Senders eingetragen sind: Website, Apps, Verzeichnisse wie radio.de und TuneIn.
      Hake eine Stelle ab, sobald sie auf die neuen Adressen zeigt.
    </p>
    <ErrorAlert :message="loadError" />
    <ErrorAlert title="Stelle nicht geändert" :message="rowAction.error.value" />
    <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>

    <p v-if="!data && !loadError" class="rp-loading" role="status">Lade die Umzugsliste …</p>
    <template v-if="data">
      <div v-if="data.summary.total" class="rp-migration-progress">
        <p class="rp-migration-progress__label" data-testid="migration-progress">{{ progress }}</p>
        <div class="bc-progress" :class="{ 'bc-progress--warn': percent < 100 }" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100" :aria-label="progress">
          <span :style="{ width: `${percent}%` }">{{ percent }} %</span>
        </div>
      </div>

      <table v-if="data.items.length" class="bc-table">
        <thead>
          <tr><th>Stelle</th><th class="bc-hide-narrow">Art</th><th>Umgestellt</th><th><span class="bc-sr">Aktionen</span></th></tr>
        </thead>
        <tbody>
          <tr v-for="item in data.items" :key="item.id">
            <td>
              <span class="bc-row-title">
                <StatusIcon :state="item.switched ? 'ok' : 'warn'" :label="item.switched ? 'umgestellt' : 'noch offen'" />
                {{ item.label }}
                <a v-if="item.url" :href="item.url" target="_blank" rel="noopener noreferrer" :title="item.url"><ExternalLink aria-hidden="true" class="rp-inline-icon" /><span class="bc-sr">{{ item.label }} öffnen</span></a>
              </span>
              <span class="bc-row-sub"><span class="bc-only-narrow">{{ item.kind_label }}</span><template v-if="item.note"><span class="bc-only-narrow"> · </span>{{ item.note }}</template></span>
            </td>
            <td class="bc-hide-narrow">{{ item.kind_label }}</td>
            <td><SwitchField :model-value="item.switched" :label="`${item.label} umgestellt`" :disabled="!manage || rowAction.busy.value" @update:model-value="(value: boolean) => toggle(item, value)" /></td>
            <td class="rp-row-actions">
              <button v-if="manage" class="bc-button bc-button--icon" type="button" :title="`${item.label} entfernen`" :disabled="rowAction.busy.value" @click="remove(item)">
                <Trash2 aria-hidden="true" /><span class="bc-sr">{{ item.label }} entfernen</span>
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="rp-hint">Die Umzugsliste ist noch leer.</p>

      <form v-if="manage" class="rp-stack" @submit.prevent="create">
        <h4 class="rp-subtitle">Neue Stelle</h4>
        <ErrorAlert title="Stelle nicht aufgenommen" :message="error" />
        <div class="rp-grid-2">
          <div>
            <label for="migration-label">Bezeichnung</label>
            <input id="migration-label" v-model="form.label" class="bc-input" required maxlength="120" placeholder="z. B. radio.de" :aria-invalid="!!fields.label" :aria-describedby="describedBy(fields.label, 'migration-label')" />
            <FieldError for-id="migration-label" :message="fields.label" />
          </div>
          <div>
            <label for="migration-kind">Art</label>
            <select id="migration-kind" v-model="form.kind" class="bc-select">
              <option v-for="k in data.kinds" :key="k.key" :value="k.key">{{ k.label }}</option>
            </select>
          </div>
          <div>
            <label for="migration-url">Adresse (optional)</label>
            <input id="migration-url" v-model="form.url" class="bc-input rp-mono" type="url" maxlength="500" placeholder="https://" :aria-invalid="!!fields.url" :aria-describedby="describedBy(fields.url, 'migration-url')" />
            <FieldError for-id="migration-url" :message="fields.url" />
          </div>
          <div>
            <label for="migration-note">Notiz (optional)</label>
            <input id="migration-note" v-model="form.note" class="bc-input" maxlength="2000" placeholder="z. B. Formular beim Support" />
          </div>
        </div>
        <div class="rp-actions"><button class="bc-button" type="submit" :disabled="busy">In die Liste aufnehmen</button></div>
      </form>
    </template>
  </section>
</template>
