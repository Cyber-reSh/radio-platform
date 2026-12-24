<script setup lang="ts">
import { ref } from 'vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import { api } from '@/api'
import { describedBy } from '@/lib/fieldError'
import { useForm } from '@/lib/useForm'
import { session } from '@/session'

const current = ref('')
const next = ref('')
const message = ref<string | null>(null)
const { busy, error, fields, run } = useForm()

async function save(): Promise<void> {
  message.value = null
  const result = await run(() => api<{ message: string }>('POST', '/api/account/password', { current_password: current.value, password: next.value }))
  if (!result) return
  message.value = result.message
  current.value = ''
  next.value = ''
}
</script>

<template>
  <section class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Passwort</h2></div>
    <form data-testid="password-form" @submit.prevent="save">
      <div class="bc-panel__body">
        <ErrorAlert title="Passwort nicht geändert" :message="error" />
        <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>
        <!-- Passwortmanager ordnen das neue Passwort über dieses Feld dem richtigen Konto zu. -->
        <input type="text" autocomplete="username" :value="session.user?.email" hidden readonly />
        <div class="bc-formgrid">
          <label for="password-current">Aktuelles Passwort</label>
          <input id="password-current" v-model="current" class="bc-input" type="password" autocomplete="current-password" required :aria-invalid="!!fields.current_password" :aria-describedby="describedBy(fields.current_password, 'password-current')" />
          <FieldError for-id="password-current" :message="fields.current_password" />
          <label for="password-new">Neues Passwort</label>
          <input id="password-new" v-model="next" class="bc-input" type="password" autocomplete="new-password" required :aria-invalid="!!fields.password" :aria-describedby="describedBy(fields.password, 'password-new', 'password-new-hint')" />
          <FieldError for-id="password-new" :message="fields.password" />
          <p id="password-new-hint" class="bc-formgrid__hint" style="margin-top: 0">Auf allen anderen Geräten wirst du damit abgemeldet.</p>
        </div>
      </div>
      <div class="bc-panel__foot"><button class="bc-button" type="submit" :disabled="busy">Passwort ändern</button></div>
    </form>
  </section>
</template>
