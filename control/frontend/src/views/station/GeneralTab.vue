<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { ref } from 'vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api } from '@/api'
import { session } from '@/session'
import { useForm } from '@/lib/useForm'
import { confirmAction, listenersSentence } from '@/lib/confirm'
import { stationListeners } from '@/lib/impact'
import type { StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const name = ref(props.station.name)
const enabled = ref(props.station.enabled)
const hls = ref(props.station.hls?.enabled ?? false)
const alertEmails = ref(props.station.alert_emails.join('\n'))
const saved = ref(false)
const { busy, error, fields, run } = useForm()
const testForm = useForm()
const testSent = ref<string | null>(null)

async function sendTestAlert(): Promise<void> {
  testSent.value = null
  const result = await testForm.run(() => api<{ message: string }>('POST', `/api/stations/${props.station.slug}/alerts/test`))
  if (result !== undefined) testSent.value = result.message
}

async function save(): Promise<void> {
  saved.value = false
  const body: Record<string, unknown> = { name: name.value, alert_emails: alertEmails.value.split(/\s*[\n,;]\s*/).filter(Boolean) }
  if (session.user?.is_operator) body.enabled = enabled.value
  if (props.station.enabled && body.enabled === false) {
    const { total } = await stationListeners(props.station.slug)
    const ok = await confirmAction({
      title: `${props.station.name} ausschalten?`,
      lines: [
        'Die Plattform nimmt danach keine Zuspielung mehr an, und alle Streams des Senders verstummen.',
        total ? `${listenersSentence(total)} ${total === 1 ? 'Er verliert' : 'Sie verlieren'} die Verbindung.` : listenersSentence(total),
      ],
      confirmLabel: 'Sender ausschalten',
      tone: 'danger',
    })
    if (!ok) return
  }
  if (props.station.hls && hls.value !== props.station.hls.enabled) {
    const { total } = await stationListeners(props.station.slug)
    const ok = await confirmAction({
      title: hls.value ? 'HLS einschalten?' : 'HLS ausschalten?',
      lines: [
        'Der Encoder des Senders startet dafür neu; die Streams setzen dabei kurz aus.',
        hls.value ? 'Danach gibt es den Sender zusätzlich als HLS. Die bisherigen Streams bleiben.' : 'Player mit HLS spielen danach ihren gewählten Stream weiter.',
        listenersSentence(total),
      ],
      confirmLabel: hls.value ? 'HLS einschalten' : 'HLS ausschalten',
    })
    if (!ok) return
    body.hls_enabled = hls.value
  }
  const result = await run(() => api('PATCH', `/api/stations/${props.station.slug}`, body))
  if (result === undefined) return
  saved.value = true
  emit('changed')
}
</script>

<template>
  <form @submit.prevent="save">
    <div class="bc-panel__body">
      <ErrorAlert title="Nicht gespeichert" :message="error" />
      <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p class="bc-alert__title">Gespeichert</p><p>Die Angaben zum Sender sind übernommen.</p></div>
      <div class="bc-formgrid">
        <label for="station-name">Name</label>
        <input id="station-name" v-model="name" class="bc-input" :disabled="!manage" required maxlength="120" :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'station-name')" />
        <FieldError for-id="station-name" :message="fields.name" />
        <span class="bc-formgrid__label" id="station-enabled-label">Eingeschaltet</span>
        <div>
          <SwitchField v-model="enabled" label="Sender eingeschaltet" :disabled="!session.user?.is_operator" aria-labelledby="station-enabled-label" />
          <p class="rp-hint">Ausgeschaltet nimmt die Plattform keine Zuspielung an und liefert keine Streams. Das schaltet der Betreiber.</p>
        </div>
        <template v-if="station.hls">
          <span class="bc-formgrid__label" id="station-hls-label">HLS</span>
          <div>
            <SwitchField v-model="hls" label="HLS mit wechselnder Qualität" :disabled="!manage || (!station.hls.available && !hls)" aria-labelledby="station-hls-label" data-testid="station-hls" />
            <p class="rp-hint">Mit HLS wechseln Player je nach Verbindung selbst zwischen den Qualitäten. Der Ton kommt darüber rund 10 bis 20 Sekunden später an als über die Icecast-Streams; die bleiben daneben bestehen.</p>
            <p v-if="!station.hls.available" class="rp-hint" data-testid="station-hls-unavailable">Auf dieser Plattform fehlt der Schlüssel für HLS. Sobald der Betreiber neu ausgerollt hat, lässt sich der Schalter umlegen.</p>
            <FieldError for-id="station-hls" :message="fields.hls_enabled" />
            <div v-if="station.hls.enabled" class="rp-inline-action">
              <CopyField :value="station.hls.url" label="Adresse der HLS-Hauptliste" />
            </div>
          </div>
        </template>
        <label for="station-alerts">Kontakte für Alarme</label>
        <div>
          <textarea id="station-alerts" v-model="alertEmails" class="bc-textarea" rows="3" :disabled="!manage" :aria-invalid="!!fields.alert_emails" :aria-describedby="describedBy(fields.alert_emails, 'station-alerts', 'station-alerts-hint')"></textarea>
          <FieldError for-id="station-alerts" :message="fields.alert_emails" />
          <p id="station-alerts-hint" class="rp-hint">Eine E-Mail-Adresse je Zeile. Diese Adressen erfahren, wenn die Zuspielung ausfällt oder nur Stille sendet und wenn sie wieder läuft. Ohne Eintrag gehen die Mails an die Sender-Admins.{{ manage ? ' Kanäle fürs Handy richtest du weiter unten ein.' : '' }}</p>
          <div v-if="manage" class="rp-inline-action">
            <button class="bc-button bc-button--secondary" type="button" :disabled="testForm.busy.value" data-testid="alert-test" @click="sendTestAlert">Testalarm schicken</button>
            <p class="rp-hint">Schickt eine Testmail an die gespeicherten Kontakte. Speichere neue Adressen vorher.</p>
          </div>
          <ErrorAlert title="Testalarm nicht verschickt" :message="testForm.error.value" />
          <MailSentNotice title="Testalarm ist unterwegs" :message="testSent" />
        </div>
      </div>
    </div>
    <div v-if="manage" class="bc-panel__foot">
      <button class="bc-button" type="submit" :disabled="busy">Speichern</button>
    </div>
  </form>
</template>
