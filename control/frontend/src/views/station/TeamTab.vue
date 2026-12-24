<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { onMounted, ref } from 'vue'
import { Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import OpenInvitations from '@/components/OpenInvitations.vue'
import ApplySelect from '@/components/ApplySelect.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { session } from '@/session'
import { ROLE_LABELS } from '@/lib/roles'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import type { Member, MembershipRole, StationDetail } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const members = ref<Member[] | null>(null)
const error = ref<string | null>(null)
const email = ref('')
const role = ref<MembershipRole>('station_team')
const invited = ref<string | null>(null)
const invite = useForm()
const openInvitations = ref<InstanceType<typeof OpenInvitations> | null>(null)
const roleChange = ref<string | null>(null)
const roleOptions: { value: MembershipRole; label: string }[] = [
  { value: 'station_admin', label: ROLE_LABELS.station_admin },
  { value: 'station_team', label: ROLE_LABELS.station_team },
  { value: 'advertiser', label: ROLE_LABELS.advertiser },
]

async function load(): Promise<void> {
  error.value = null
  try {
    members.value = (await api<{ members: Member[] }>('GET', `/api/stations/${props.station.slug}/members`)).members
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function changeRole(member: Member, next: MembershipRole): Promise<void> {
  error.value = null
  roleChange.value = member.user_id
  try {
    await api('PATCH', `/api/stations/${props.station.slug}/members/${member.user_id}`, { role: next })
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
  roleChange.value = null
}

async function remove(member: Member): Promise<void> {
  const ok = await confirmAction({
    title: 'Aus dem Team entfernen?',
    lines: [`${member.name} sieht ${props.station.name} danach nicht mehr. Das Konto bleibt bestehen und lässt sich wieder einladen.`],
    confirmLabel: 'Aus dem Team entfernen',
    tone: 'danger',
  })
  if (!ok) return
  error.value = null
  try {
    await api('DELETE', `/api/stations/${props.station.slug}/members/${member.user_id}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
}

async function sendInvite(): Promise<void> {
  invited.value = null
  const result = await invite.run(() => api<{ message: string }>('POST', '/api/invitations', { email: email.value, role: role.value, station: props.station.slug }))
  if (!result) return
  invited.value = result.message
  email.value = ''
  await Promise.all([load(), openInvitations.value?.reload()])
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body" style="padding-bottom: 0">
    <ErrorAlert :message="error" />
  </div>
  <p v-if="!members && !error" class="rp-loading bc-panel__body">Lade Team …</p>
  <p v-else-if="members && members.length === 0" class="rp-empty bc-panel__body" data-testid="team-empty">
    Noch niemand im Team.{{ manage ? ' Lade unten die erste Person ein; sie bekommt eine Mail mit einem Link zum Anmelden.' : '' }}
  </p>
  <div v-else-if="members" class="bc-table-wrap">
    <table class="bc-table">
      <thead><tr><th>Name</th><th class="bc-hide-narrow">Rolle</th><th class="bc-hide-narrow">Zuletzt angemeldet</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
      <tbody>
        <tr v-for="member in members" :key="member.user_id">
          <td>
            <span class="bc-row-title">{{ member.name }}</span>
            <span class="bc-row-sub">{{ member.email }}<span class="bc-only-narrow"> · {{ member.role_label }} · {{ formatDateTime(member.last_login_at) }}</span></span>
          </td>
          <td class="bc-hide-narrow">
            <ApplySelect
              :model-value="member.role"
              :options="roleOptions"
              :label="`Rolle von ${member.name}`"
              :disabled="member.user_id === session.user?.id && !session.user?.is_operator"
              :busy="roleChange === member.user_id"
              @apply="(value: MembershipRole) => changeRole(member, value)"
            />
          </td>
          <td class="bc-hide-narrow">{{ formatDateTime(member.last_login_at) }}</td>
          <td>
            <div class="bc-row-actions">
              <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${member.name} entfernen`" @click="remove(member)">
                <Trash2 aria-hidden="true" /><span class="bc-sr">{{ member.name }} entfernen</span>
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <OpenInvitations v-if="manage" ref="openInvitations" :station="station.slug" />
  <form class="bc-panel__body" @submit.prevent="sendInvite">
    <h3 style="margin-top: 0">Jemanden einladen</h3>
    <ErrorAlert title="Einladung nicht verschickt" :message="invite.error.value" />
    <MailSentNotice title="Einladung verschickt" :message="invited" />
    <div class="bc-formgrid">
      <label for="invite-email">E-Mail-Adresse</label>
      <input id="invite-email" v-model="email" class="bc-input" type="email" required :aria-invalid="!!invite.fields.value.email" :aria-describedby="describedBy(invite.fields.value.email, 'invite-email')" />
      <FieldError for-id="invite-email" :message="invite.fields.value.email" />
      <label for="invite-role">Rolle</label>
      <div>
        <select id="invite-role" v-model="role" class="bc-select">
          <option value="station_team">Sender-Team: sieht Streams, Daten und Statistik</option>
          <option value="station_admin">Sender-Admin: verwaltet zusätzlich Zuspielung, Hörer-Streams und Team</option>
          <option value="advertiser">Werbekunde: sieht nur die abgeschlossenen Mediadaten</option>
        </select>
      </div>
    </div>
    <div class="rp-actions rp-actions--end" style="margin-top: 16px"><button class="bc-button" type="submit" :disabled="invite.busy.value">Einladung schicken</button></div>
  </form>
</template>
