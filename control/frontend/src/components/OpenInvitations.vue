<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { Send, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import type { OpenInvitation } from '@/types'

/** Einladungen, die noch niemand angenommen hat: ins Team eines Senders oder ohne `station` in den Betrieb. */
const props = defineProps<{ station?: string }>()
const invitations = ref<OpenInvitation[]>([])
const error = ref<string | null>(null)
const sent = ref<string | null>(null)
const busy = ref(false)

async function load(): Promise<void> {
  const query = props.station ? `?station=${encodeURIComponent(props.station)}` : ''
  invitations.value = (await api<{ invitations: OpenInvitation[] }>('GET', `/api/invitations${query}`)).invitations ?? []
}

/** Führt $action aus und lädt danach neu, auch nach einem Fehler: Dann hat sich der Stand meist geändert. */
async function act(action: () => Promise<void>): Promise<void> {
  busy.value = true
  error.value = null
  sent.value = null
  try {
    await action()
  } catch (e) {
    error.value = errorMessage(e)
  }
  try {
    await load()
  } catch (e) {
    error.value ??= errorMessage(e)
  }
  busy.value = false
}

const reload = (): Promise<void> => act(async () => undefined)
const resend = (invitation: OpenInvitation): Promise<void> => act(async () => {
  sent.value = (await api<{ message: string }>('POST', `/api/invitations/${invitation.id}/resend`)).message
})

async function revoke(invitation: OpenInvitation): Promise<void> {
  const ok = await confirmAction({
    title: 'Einladung zurückziehen?',
    lines: [`Der Link aus der Mail an ${invitation.email} gilt danach nicht mehr. Du kannst die Adresse jederzeit neu einladen.`],
    confirmLabel: 'Einladung zurückziehen',
    tone: 'danger',
  })
  if (ok) await act(() => api('DELETE', `/api/invitations/${invitation.id}`))
}

const deadline = (i: OpenInvitation): string => `${i.expired ? 'abgelaufen am' : 'gilt bis'} ${formatDateTime(i.expires_at)}`

onMounted(reload)
defineExpose({ reload })
</script>

<template>
  <div v-if="invitations.length || error || sent" class="bc-panel__body rp-stack" data-testid="open-invitations">
    <h3 class="rp-section-title">Offene Einladungen</h3>
    <ErrorAlert title="Einladung nicht geändert" :message="error" />
    <MailSentNotice title="Einladung erneut verschickt" :message="sent" />
    <table v-if="invitations.length" class="bc-table">
      <thead><tr><th class="rp-col-wide">E-Mail-Adresse</th><th class="bc-hide-narrow">Rolle</th><th class="bc-hide-narrow">Frist</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
      <tbody>
        <tr v-for="invitation in invitations" :key="invitation.id">
          <td>
            <span class="bc-row-title">
              <StatusIcon :state="invitation.expired ? 'warn' : 'off'" :label="invitation.expired ? 'Abgelaufen' : 'Noch nicht angenommen'" /> <span class="rp-invitee">{{ invitation.email }}</span>
            </span>
            <span class="bc-row-sub">
              <span class="bc-hide-narrow">{{ invitation.invited_by ? `Eingeladen von ${invitation.invited_by}` : 'Eingeladen' }} am {{ formatDateTime(invitation.created_at) }}</span>
              <span class="bc-only-narrow">{{ invitation.role_label }} · {{ deadline(invitation) }}</span>
            </span>
          </td>
          <td class="bc-hide-narrow">{{ invitation.role_label }}</td>
          <td class="bc-hide-narrow">{{ deadline(invitation) }}</td>
          <td>
            <div class="bc-row-actions">
              <button class="bc-button bc-button--icon" type="button" :title="`Einladung an ${invitation.email} erneut schicken`" :disabled="busy" @click="resend(invitation)">
                <Send aria-hidden="true" /><span class="bc-sr">Einladung an {{ invitation.email }} erneut schicken</span>
              </button>
              <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`Einladung an ${invitation.email} zurückziehen`" :disabled="busy" @click="revoke(invitation)">
                <Trash2 aria-hidden="true" /><span class="bc-sr">Einladung an {{ invitation.email }} zurückziehen</span>
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
/* Eine lange Adresse bricht um, sonst schiebt sie die Knöpfe aus dem Bild. */
.rp-invitee { overflow-wrap: anywhere; }
</style>
