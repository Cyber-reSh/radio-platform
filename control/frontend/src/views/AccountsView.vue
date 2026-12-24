<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { Lock, LockOpen, ShieldOff } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import PageTitle from '@/components/PageTitle.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { ROLE_LABELS } from '@/lib/roles'
import { useForm } from '@/lib/useForm'
import type { AccountRow } from '@/types'

const accounts = ref<AccountRow[] | null>(null)
const loadError = ref<string | null>(null)
const { busy, error, run } = useForm()

async function load(): Promise<void> {
  try {
    accounts.value = (await api<{ accounts: AccountRow[] }>('GET', '/api/accounts')).accounts
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function change(account: AccountRow, action: 'lock' | 'unlock' | 'second-factor/reset'): Promise<void> {
  const updated = await run(() => api<AccountRow>('POST', `/api/accounts/${account.id}/${action}`))
  if (updated) accounts.value = accounts.value?.map((row) => (row.id === updated.id ? updated : row)) ?? null
}

async function lock(account: AccountRow): Promise<void> {
  const ok = await confirmAction({
    title: 'Konto sperren?',
    lines: [`${account.name} wird sofort überall abgemeldet und kommt nicht mehr hinein, bis du das Konto wieder entsperrst. Sender und Rollen bleiben gespeichert.`],
    confirmLabel: 'Konto sperren',
    tone: 'danger',
  })
  if (ok) await change(account, 'lock')
}

async function resetFactor(account: AccountRow): Promise<void> {
  const ok = await confirmAction({
    title: 'Zweiten Faktor zurücksetzen?',
    lines: [`${account.name} meldet sich danach nur mit dem Passwort an und kann den zweiten Faktor neu einrichten. Prüfe vorher, dass die Bitte wirklich von dieser Person kommt, am besten am Telefon.`],
    confirmLabel: 'Zweiten Faktor zurücksetzen',
    tone: 'danger',
  })
  if (ok) await change(account, 'second-factor/reset')
}

function roles(account: AccountRow): string[] {
  return [...(account.is_operator ? ['Betreiber'] : []), ...account.memberships.map((m) => `${m.station_name} (${ROLE_LABELS[m.role]})`)]
}

function lastLogin(account: AccountRow): string {
  return account.last_login_at ? formatDateTime(account.last_login_at) : 'noch nie'
}

function protection(account: AccountRow): string {
  const parts = [...(account.second_factor ? ['Zweiter Faktor'] : []), ...(account.passkeys > 0 ? [account.passkeys === 1 ? '1 Passkey' : `${account.passkeys} Passkeys`] : [])]

  return parts.length ? parts.join(', ') : 'nur Passwort'
}

onMounted(load)
</script>

<template>
  <PageTitle title="Konten" lead="Alle Personen mit Zugang zur Plattform. Neue lädst du beim jeweiligen Sender unter „Team“ ein." />
  <ErrorAlert title="Konten nicht geladen" :message="loadError" />
  <ErrorAlert title="Konto nicht geändert" :message="error" />
  <section class="bc-panel">
    <p v-if="!accounts && !loadError" class="rp-loading bc-panel__body" role="status">Lade Konten …</p>
    <div v-else-if="accounts" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Name</th><th class="bc-hide-narrow">Sender und Rollen</th><th class="bc-hide-narrow">Angemeldet</th><th class="bc-hide-narrow">Schutz</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="account in accounts" :key="account.id" data-testid="account-row">
            <td>
              <span class="bc-row-title"><template v-if="account.locked_at"><StatusIcon state="error" :label="`gesperrt seit ${formatDateTime(account.locked_at)}`" />&nbsp;</template>{{ account.name }}<template v-if="account.is_self"> (du)</template></span>
              <span class="bc-row-sub">{{ account.email.split('@')[0] }}@<wbr />{{ account.email.split('@')[1] }}<span class="bc-only-narrow"> · {{ roles(account).join(', ') || 'ohne Sender' }} · {{ account.last_login_at ? `zuletzt angemeldet ${lastLogin(account)}` : 'noch nie angemeldet' }} · {{ protection(account) }}</span></span>
            </td>
            <td class="bc-hide-narrow">
              <template v-if="roles(account).length"><span v-for="role in roles(account)" :key="role" class="rp-role">{{ role }}</span></template>
              <span v-else class="rp-muted">ohne Sender</span>
            </td>
            <td class="bc-hide-narrow">{{ lastLogin(account) }}</td>
            <td class="bc-hide-narrow"><StatusIcon :state="account.second_factor || account.passkeys > 0 ? 'ok' : 'off'" :label="protection(account)" /></td>
            <td>
              <div v-if="!account.is_self" class="bc-row-actions">
                <button v-if="account.second_factor" class="bc-button bc-button--icon" type="button" :title="`Zweiten Faktor von ${account.name} zurücksetzen`" :disabled="busy" data-testid="factor-reset" @click="resetFactor(account)">
                  <ShieldOff aria-hidden="true" /><span class="bc-sr">Zweiten Faktor von {{ account.name }} zurücksetzen</span>
                </button>
                <button v-if="account.locked_at" class="bc-button bc-button--icon" type="button" :title="`${account.name} entsperren`" :disabled="busy" data-testid="account-unlock" @click="change(account, 'unlock')">
                  <LockOpen aria-hidden="true" /><span class="bc-sr">{{ account.name }} entsperren</span>
                </button>
                <button v-else class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${account.name} sperren`" :disabled="busy" data-testid="account-lock" @click="lock(account)">
                  <Lock aria-hidden="true" /><span class="bc-sr">{{ account.name }} sperren</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
.rp-role { display: block; }
</style>
