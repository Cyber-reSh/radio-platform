<script setup lang="ts">
import { computed, ref } from 'vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import { api } from '@/api'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { restartLines, stationListeners } from '@/lib/impact'
import { useForm } from '@/lib/useForm'
import type { Connection, StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean; connection: Connection | null }>()
const emit = defineEmits<{ changed: [] }>()
const form = ref({ reserve_mode: props.station.reserve_mode ?? 'off', reserve_pull_url: props.station.reserve_pull_url ?? '' })
const saved = ref<string | null>(null)
const { busy, error, fields, run } = useForm()

const SAVED = {
  off: 'Die Reservequelle ist ausgeschaltet. Bei einem Ausfall läuft wieder das Ersatzprogramm.',
  push: 'Die Reservequelle ist eingerichtet. Trag die Zugangsdaten im zweiten Sendeprogramm ein; im Reiter „Live“ siehst du, ob es bereitsteht.',
  pull: 'Die Reservequelle ist eingerichtet. Die Plattform holt den Stream ab jetzt dauerhaft ab; im Reiter „Live“ siehst du, ob er bereitsteht.',
}
/** Die Zugangsdaten gehören zum gespeicherten Stand, das Formular kann schon weiter sein. */
const access = computed(() => (form.value.reserve_mode === 'push' ? props.connection?.reserve ?? null : null))
/** Mit einem Eingang ohne TLS nimmt auch die Reservequelle diese Adresse. */
const plain = computed(() => props.connection?.ingest_legacy ?? null)
const changed = computed(() => form.value.reserve_mode !== (props.station.reserve_mode ?? 'off')
  || (form.value.reserve_mode === 'pull' && form.value.reserve_pull_url !== (props.station.reserve_pull_url ?? '')))

async function save(): Promise<void> {
  saved.value = null
  if (!changed.value) return
  const mode = form.value.reserve_mode
  const { total } = await stationListeners(props.station.slug)
  const ok = await confirmAction({
    title: mode === 'off' ? 'Reservequelle ausschalten?' : 'Reservequelle einrichten?',
    lines: restartLines(props.station.name, total),
    confirmLabel: mode === 'off' ? 'Reservequelle ausschalten' : 'Reservequelle einrichten',
  })
  if (!ok) return
  const body = { reserve_mode: mode, reserve_pull_url: mode === 'pull' ? form.value.reserve_pull_url : null }
  if (await run(() => api('PATCH', `/api/stations/${props.station.slug}`, body)) === undefined) return
  saved.value = SAVED[mode]
  emit('changed')
}

async function newPassword(): Promise<void> {
  const { total } = await stationListeners(props.station.slug)
  const ok = await confirmAction({
    title: 'Neues Passwort für die Reservequelle erzeugen?',
    lines: ['Das zweite Sendeprogramm verbindet sich erst wieder, wenn du dort das neue Passwort einträgst. Bis dahin fehlt die Reserve.', ...restartLines(props.station.name, total)],
    confirmLabel: 'Neues Passwort erzeugen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await run(() => api<{ message: string }>('POST', `/api/stations/${props.station.slug}/reserve-password`))
  if (!result) return
  saved.value = result.message
  emit('changed')
}
</script>

<template>
  <section class="rp-stack" aria-labelledby="reserve-title" data-testid="reserve">
    <h3 id="reserve-title" class="rp-section-title">Reservequelle</h3>
    <p class="rp-hint">
      Ein zweites Programm, das bereitsteht. Ist die Zuspielung getrennt oder sendet sie nur Stille, übernimmt die Reservequelle
      von selbst, und mit dem ersten Ton der Zuspielung läuft wieder das Hauptprogramm.
    </p>
    <ErrorAlert :message="error" />
    <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p>{{ saved }}</p></div>
    <div class="rp-grid-2">
      <form class="rp-stack" @submit.prevent="save">
        <div>
          <label for="reserve-mode">Woher kommt die Reserve?</label>
          <select id="reserve-mode" v-model="form.reserve_mode" class="bc-select" :disabled="!manage" :aria-invalid="!!fields.reserve_mode" :aria-describedby="describedBy(fields.reserve_mode, 'reserve-mode')">
            <option value="off">Keine Reservequelle</option>
            <option value="push">Ein zweites Sendeprogramm sendet zur Plattform</option>
            <option value="pull">Die Plattform holt einen anderen Stream ab</option>
          </select>
          <FieldError for-id="reserve-mode" :message="fields.reserve_mode" />
        </div>
        <div v-if="form.reserve_mode === 'pull'">
          <label for="reserve-url">Adresse des Streams</label>
          <input id="reserve-url" v-model="form.reserve_pull_url" class="bc-input rp-mono" type="url" placeholder="https://…" :disabled="!manage" :aria-invalid="!!fields.reserve_pull_url" :aria-describedby="describedBy(fields.reserve_pull_url, 'reserve-url')" />
          <FieldError for-id="reserve-url" :message="fields.reserve_pull_url" />
          <p class="rp-hint">Die Plattform hört diesen Stream dauerhaft mit, auch solange die Zuspielung läuft. Nimm einen Stream, der unabhängig von deiner Zuspielung sendet.</p>
        </div>
        <p v-if="form.reserve_mode === 'push' && !access" class="rp-hint">{{ station.reserve_mode === 'push' ? 'Lade die Zugangsdaten für das zweite Sendeprogramm …' : 'Nach dem Speichern stehen hier die Zugangsdaten für das zweite Sendeprogramm.' }}</p>
        <div v-if="manage" class="rp-actions"><button class="bc-button" type="submit" :disabled="busy || !changed">Reservequelle speichern</button></div>
      </form>

      <div v-if="manage && access && connection">
        <h4 style="margin-top: 0">Zugangsdaten für das zweite Sendeprogramm</h4>
        <dl class="rp-facts" data-testid="reserve-access">
          <dt>Server</dt><dd><CopyField :value="connection.ingest.host" label="Server der Reservequelle" /></dd>
          <dt>Port</dt>
          <dd>
            <CopyField :value="String(connection.ingest.port)" label="Port der Reservequelle" />
            <p class="rp-hint">Protokoll Icecast, mit eingeschaltetem TLS oder SSL.<template v-if="plain"> Ohne TLS: {{ plain.host }}, Port {{ plain.port }}.</template></p>
          </dd>
          <dt>Einhängepunkt (Mount)</dt><dd><CopyField :value="access.mount" label="Einhängepunkt der Reservequelle" /></dd>
          <dt>Benutzer</dt><dd><CopyField :value="access.user" label="Benutzer der Reservequelle" /></dd>
          <dt>Passwort</dt>
          <dd>
            <CopyField :value="access.password" label="Passwort der Reservequelle" secret />
            <button class="bc-button bc-button--secondary" type="button" style="margin-top: 8px" :disabled="busy" @click="newPassword">Neues Passwort erzeugen</button>
          </dd>
        </dl>
      </div>
    </div>
  </section>
</template>
