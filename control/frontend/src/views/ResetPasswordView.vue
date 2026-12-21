<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { linkToken } from '@/lib/linkToken'
import { useForm } from '@/lib/useForm'

const route = useRoute()
const password = ref('')
const done = ref<string | null>(null)
const { busy, error, run } = useForm()

async function submit(): Promise<void> {
  const result = await run(() =>
    api<{ message: string }>('POST', '/api/password/reset', { token: linkToken(route) ?? '', password: password.value }, { allowUnauthorized: true }),
  )
  if (result) done.value = result.message
}
</script>

<template>
  <AuthFrame>
    <ErrorAlert :message="error" />
    <div v-if="done" class="bc-alert bc-alert--ok" role="status">
      <p class="bc-alert__title">Passwort geändert</p>
      <p>{{ done }}</p>
    </div>
    <section class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Neues Passwort</h2></div>
      <div class="bc-panel__body">
        <form v-if="!done" class="rp-stack" @submit.prevent="submit">
          <div>
            <label for="reset-password">Neues Passwort</label>
            <input id="reset-password" v-model="password" class="bc-input" type="password" autocomplete="new-password" required />
          </div>
          <button class="bc-button" type="submit" :disabled="busy">Passwort speichern</button>
        </form>
        <div class="rp-links"><RouterLink to="/login">Zur Anmeldung</RouterLink></div>
      </div>
    </section>
  </AuthFrame>
</template>
