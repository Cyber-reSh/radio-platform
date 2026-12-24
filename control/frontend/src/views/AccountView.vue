<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { KeyRound, Pencil, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import PageTitle from '@/components/PageTitle.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { describedBy } from '@/lib/fieldError'
import { createPasskey, deviceName, passkeysSupported } from '@/lib/passkeys'
import { useForm } from '@/lib/useForm'
import { session } from '@/session'
import type { CreationOptionsJson, Passkey } from '@/types'

const passkeys = ref<Passkey[] | null>(null)
const loadError = ref<string | null>(null)
const message = ref<string | null>(null)
const editing = ref<Passkey | null>(null)
const name = ref('')
const nameField = ref<HTMLInputElement[] | null>(null)
const add = useForm()
const change = useForm()
const supported = passkeysSupported()

async function load(): Promise<void> {
  loadError.value = null
  try {
    passkeys.value = (await api<{ passkeys: Passkey[] }>('GET', '/api/passkeys')).passkeys
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function addPasskey(): Promise<void> {
  message.value = null
  const created = await add.run(async () => {
    const credential = await createPasskey(await api<CreationOptionsJson>('POST', '/api/passkeys/options'))
    return api<Passkey>('POST', '/api/passkeys', { name: deviceName(), credential })
  })
  if (!created) return
  message.value = `„${created.name}“ ist eingerichtet. Ab jetzt genügt auf der Anmeldeseite „Mit Passkey anmelden“.`
  await load()
}

async function startRename(passkey: Passkey): Promise<void> {
  message.value = null
  change.error.value = null
  change.fields.value = {}
  editing.value = passkey
  name.value = passkey.name
  await nextTick()
  nameField.value?.[0]?.select()
}

async function rename(): Promise<void> {
  const passkey = editing.value
  if (!passkey) return
  if (!await change.run(() => api<Passkey>('PATCH', `/api/passkeys/${passkey.id}`, { name: name.value }))) return
  editing.value = null
  await load()
}

async function remove(passkey: Passkey): Promise<void> {
  message.value = null
  const last = passkeys.value?.length === 1
  const ok = await confirmAction({
    title: 'Passkey entfernen?',
    lines: [`Mit „${passkey.name}“ kommst du danach nicht mehr in dein Konto.${last ? ' Es ist dein letzter Passkey; du meldest dich dann wieder mit deinem Passwort an.' : ''}`],
    confirmLabel: 'Passkey entfernen',
    tone: 'danger',
  })
  if (!ok) return
  await change.run(() => api('DELETE', `/api/passkeys/${passkey.id}`))
  await load()
}

function usage(passkey: Passkey): string {
  return passkey.last_used_at ? formatDateTime(passkey.last_used_at) : 'noch nie'
}

onMounted(load)
</script>

<template>
  <PageTitle title="Mein Konto" :lead="`${session.user?.name} · ${session.user?.email}`" />
  <section class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Passkeys</h2></div>
    <div v-if="loadError || add.error.value || change.error.value || message" class="bc-panel__body" style="padding-bottom: 0">
      <ErrorAlert title="Passkeys nicht geladen" :message="loadError" />
      <ErrorAlert title="Passkey nicht eingerichtet" :message="add.error.value" />
      <ErrorAlert title="Passkey nicht geändert" :message="change.error.value" />
      <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p class="bc-alert__title">Passkey eingerichtet</p><p>{{ message }}</p></div>
    </div>
    <p v-if="!passkeys && !loadError" class="rp-loading bc-panel__body">Lade Passkeys …</p>
    <p v-else-if="passkeys?.length === 0" class="bc-panel__body" style="margin: 0" data-testid="passkeys-empty">
      Mit einem Passkey meldest du dich ohne Passwort an: per Fingerabdruck, Gesicht oder PIN deines Geräts. Dein Passwort gilt weiter.
    </p>
    <div v-else-if="passkeys" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Name</th><th class="bc-hide-narrow">Eingerichtet</th><th class="bc-hide-narrow">Zuletzt benutzt</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="passkey in passkeys" :key="passkey.id" data-testid="passkey-row">
            <td v-if="editing?.id === passkey.id" colspan="4">
              <form @submit.prevent="rename" @keydown.escape="editing = null">
                <label for="passkey-name" class="rp-label">Name des Passkeys</label>
                <div class="rp-actions">
                  <input id="passkey-name" ref="nameField" v-model="name" class="bc-input rp-passkey-name" maxlength="60" required :aria-invalid="!!change.fields.value.name" :aria-describedby="describedBy(change.fields.value.name, 'passkey-name')" />
                  <button class="bc-button" type="submit" :disabled="change.busy.value">Speichern</button>
                  <button class="bc-button bc-button--secondary" type="button" @click="editing = null">Abbrechen</button>
                </div>
                <FieldError for-id="passkey-name" :message="change.fields.value.name" />
              </form>
            </td>
            <template v-else>
              <td>
                <span class="bc-row-title">{{ passkey.name }}</span>
                <span class="bc-row-sub"><span class="bc-only-narrow">Eingerichtet {{ formatDateTime(passkey.created_at) }} · zuletzt benutzt {{ usage(passkey) }}</span></span>
              </td>
              <td class="bc-hide-narrow">{{ formatDateTime(passkey.created_at) }}</td>
              <td class="bc-hide-narrow">{{ usage(passkey) }}</td>
              <td>
                <div class="bc-row-actions">
                  <button class="bc-button bc-button--icon" type="button" :title="`${passkey.name} umbenennen`" data-testid="passkey-rename" @click="startRename(passkey)">
                    <Pencil aria-hidden="true" /><span class="bc-sr">{{ passkey.name }} umbenennen</span>
                  </button>
                  <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${passkey.name} entfernen`" data-testid="passkey-remove" @click="remove(passkey)">
                    <Trash2 aria-hidden="true" /><span class="bc-sr">{{ passkey.name }} entfernen</span>
                  </button>
                </div>
              </td>
            </template>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="bc-panel__foot">
      <button v-if="supported" class="bc-button" type="button" :disabled="add.busy.value || !passkeys" data-testid="passkey-add" @click="addPasskey">
        <KeyRound aria-hidden="true" />{{ add.busy.value ? 'Warte auf dein Gerät …' : 'Passkey einrichten' }}
      </button>
      <p v-else style="margin: 0">Dieser Browser kann hier keine Passkeys anlegen. Öffne die Oberfläche mit https:// in einem aktuellen Browser.</p>
    </div>
  </section>
</template>
