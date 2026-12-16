<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import { api } from '@/api'
import { useForm } from '@/lib/useForm'

const email = ref('')
const sent = ref<string | null>(null)
const { busy, error, run } = useForm()

async function submit(): Promise<void> {
  const result = await run(() => api<{ message: string }>('POST', '/api/password/forgot', { email: email.value }, { allowUnauthorized: true }))
  if (result) sent.value = result.message
}
</script>

<template>
  <AuthFrame>
    <ErrorAlert :message="error" />
    <MailSentNotice title="Mail ist unterwegs" :message="sent" />
    <section class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Passwort vergessen</h2></div>
      <div class="bc-panel__body">
        <form class="rp-stack" @submit.prevent="submit">
          <p style="margin: 0">Gib die E-Mail-Adresse deines Kontos ein. Wir schicken dir einen Link, mit dem du ein neues Passwort setzt.</p>
          <div>
            <label for="forgot-email">E-Mail-Adresse</label>
            <input id="forgot-email" v-model="email" class="bc-input" type="email" autocomplete="email" required />
          </div>
          <button class="bc-button" type="submit" :disabled="busy">Link anfordern</button>
          <div class="rp-links"><RouterLink to="/login">Zurück zur Anmeldung</RouterLink></div>
        </form>
      </div>
    </section>
  </AuthFrame>
</template>
