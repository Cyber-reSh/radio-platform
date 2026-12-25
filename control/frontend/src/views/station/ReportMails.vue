<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Trash2 } from '@lucide/vue'
import AddressText from '@/components/AddressText.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { periodLabel } from '@/lib/reports'
import { useForm } from '@/lib/useForm'
import type { State, StationDetail } from '@/types'

interface Recipient {
  id: string
  email: string
  unsubscribed_at: string | null
  last_mail: { period: string; sent_at: string | null; state: 'sent' | 'pending' | 'retrying' | 'failed' } | null
}
interface MailPlan {
  active: boolean
  send_day: number
  earliest_day: number
  last_send_day: number
  next: { at: string; period: string } | null
  link_days: number
  recipients: Recipient[]
}

const props = defineProps<{ station: StationDetail }>()
const plan = ref<MailPlan | null>(null)
const loadError = ref<string | null>(null)
const sent = ref<string | null>(null)
const email = ref('')
const change = useForm()
const add = useForm()
const test = useForm()
const base = computed(() => `/api/stations/${props.station.slug}/report-mail`)
const days = computed(() => {
  if (!plan.value) return []
  const { earliest_day: first, last_send_day: last, send_day: chosen } = plan.value
  const all = Array.from({ length: Math.max(0, last - first + 1) }, (_, i) => first + i)

  return all.includes(chosen) ? all : [chosen, ...all]
})

async function load(): Promise<void> {
  loadError.value = null
  try {
    plan.value = await api<MailPlan>('GET', base.value)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function save(body: { active?: boolean; send_day?: number }): Promise<void> {
  const result = await change.run(() => api<MailPlan>('PUT', base.value, body))
  if (result) plan.value = result
}

async function addRecipient(): Promise<void> {
  const result = await add.run(() => api<MailPlan>('POST', `${base.value}/recipients`, { email: email.value }))
  if (!result) return
  plan.value = result
  email.value = ''
}

async function remove(recipient: Recipient): Promise<void> {
  const ok = await confirmAction({
    title: `${recipient.email} entfernen?`,
    lines: ['An diese Adresse gehen keine Mediadaten mehr. Links aus früheren Mails gelten bis zu ihrem Ablauf; zurückziehen kannst du sie unter „Freigabelinks für Werbekunden“.'],
    confirmLabel: 'Empfänger entfernen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await change.run(() => api<MailPlan>('DELETE', `${base.value}/recipients/${recipient.id}`))
  if (result) plan.value = result
}

async function sendTest(): Promise<void> {
  sent.value = null
  const result = await test.run(() => api<{ message: string }>('POST', `${base.value}/test`))
  if (result) sent.value = result.message
}

function state(recipient: Recipient): { state: State; label: string } {
  if (recipient.unsubscribed_at) return { state: 'off', label: `Abgemeldet am ${formatDateTime(recipient.unsubscribed_at)}` }
  const mail = recipient.last_mail
  if (!mail) return { state: 'off', label: 'Noch keine Mail' }
  const month = periodLabel(mail.period)
  if (mail.state === 'sent') return { state: 'ok', label: `${month} verschickt am ${formatDateTime(mail.sent_at)}` }
  if (mail.state === 'failed') return { state: 'error', label: `${month} ließ sich nicht zustellen. Prüfe die Adresse.` }
  if (mail.state === 'retrying') return { state: 'warn', label: `${month} kam noch nicht durch, weitere Versuche folgen` }

  return { state: 'warn', label: `${month} geht gerade raus` }
}

onMounted(load)
</script>

<template>
  <section class="bc-panel__body rp-tab-part rp-stack" aria-labelledby="report-mail-title">
    <h3 id="report-mail-title" class="rp-subtitle">Mediadaten per Mail</h3>
    <ErrorAlert title="Versand nicht geladen" :message="loadError" />
    <template v-if="plan">
      <p class="rp-hint">
        Jeder Empfänger bekommt einmal im Monat die wichtigsten Zahlen des Vormonats und einen Link auf den ganzen Bericht. Der Link gilt
        {{ plan.link_days === 1 ? 'einen Tag' : `${plan.link_days} Tage` }}.
      </p>
      <ErrorAlert title="Nicht gespeichert" :message="change.error.value" />
      <div class="bc-formgrid">
        <span id="report-mail-label" class="bc-formgrid__label">Jeden Monat verschicken</span>
        <SwitchField :model-value="plan.active" label="Mediadaten jeden Monat verschicken" aria-labelledby="report-mail-label" data-testid="report-mail-active" :disabled="change.busy.value" @update:model-value="(active: boolean) => save({ active })" />
        <label for="report-mail-day">Versandtag</label>
        <select id="report-mail-day" class="bc-select" :value="plan.send_day" :disabled="change.busy.value" @change="save({ send_day: Number(($event.target as HTMLSelectElement).value) })">
          <option v-for="day in days" :key="day" :value="day">{{ day }}. des Monats</option>
        </select>
      </div>
      <p v-if="plan.next && plan.recipients.some((r) => !r.unsubscribed_at)" class="rp-hint" data-testid="report-mail-next">Nächster Versand: {{ formatDateTime(plan.next.at) }}, mit den Zahlen für {{ periodLabel(plan.next.period) }}.</p>
      <p v-else-if="plan.active" class="rp-hint" data-testid="report-mail-next">Trag mindestens einen Empfänger ein, damit etwas rausgeht.</p>

      <table v-if="plan.recipients.length" class="bc-table">
        <thead><tr><th>Empfänger</th><th class="bc-hide-narrow">Letzte Mail</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="recipient in plan.recipients" :key="recipient.id">
            <td>
              <span class="bc-row-title rp-recipient"><span class="bc-only-narrow"><StatusIcon v-bind="state(recipient)" /></span><AddressText :text="recipient.email" /></span>
              <span class="bc-row-sub bc-only-narrow">{{ state(recipient).label }}</span>
            </td>
            <td class="bc-hide-narrow"><StatusIcon v-bind="state(recipient)" show-label /></td>
            <td>
              <div v-if="!recipient.unsubscribed_at" class="bc-row-actions">
                <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${recipient.email} entfernen`" :disabled="change.busy.value" @click="remove(recipient)">
                  <Trash2 aria-hidden="true" /><span class="bc-sr">{{ recipient.email }} entfernen</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>

      <form class="rp-inline-form" @submit.prevent="addRecipient">
        <ErrorAlert title="Empfänger nicht eingetragen" :message="add.error.value" />
        <div>
          <label class="rp-label" for="report-mail-email">E-Mail-Adresse</label>
          <input id="report-mail-email" v-model="email" class="bc-input" type="email" required maxlength="180" autocomplete="off" placeholder="werbung@autohaus.example" :aria-invalid="!!add.fields.value.email" :aria-describedby="describedBy(add.fields.value.email, 'report-mail-email', 'report-mail-email-hint')" />
          <FieldError for-id="report-mail-email" :message="add.fields.value.email" />
        </div>
        <button class="bc-button" type="submit" :disabled="add.busy.value">Empfänger eintragen</button>
      </form>
      <p id="report-mail-email-hint" class="rp-hint">Trag nur Empfänger ein, die den Bericht haben möchten. In jeder Mail steht ein Link zum Abmelden.</p>

      <ErrorAlert title="Testmail nicht verschickt" :message="test.error.value" />
      <MailSentNotice title="Testmail unterwegs" :message="sent" />
      <div class="rp-actions"><button class="bc-button bc-button--secondary" type="button" data-testid="report-mail-test" :disabled="test.busy.value" @click="sendTest">Testmail an mich schicken</button></div>
    </template>
  </section>
</template>

<style scoped>
.rp-recipient { display: flex; gap: 6px; align-items: flex-start; }
</style>
