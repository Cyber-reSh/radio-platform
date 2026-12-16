<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { setUser } from '@/session'
import { safeRedirect } from '@/lib/redirect'
import { useForm } from '@/lib/useForm'
import type { Me } from '@/types'

const route = useRoute()
const router = useRouter()
const email = ref('')
const password = ref('')
const { busy, error, run } = useForm()

async function submit(): Promise<void> {
  const me = await run(() => api<Me>('POST', '/api/login', { email: email.value, password: password.value }, { allowUnauthorized: true }))
  if (!me) return
  setUser(me)
  await router.push(safeRedirect(route.query.from))
}
</script>

<template>
  <AuthFrame>
    <ErrorAlert title="Anmeldung fehlgeschlagen" :message="error" />
    <section class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Anmelden</h2></div>
      <div class="bc-panel__body">
        <form class="rp-stack" @submit.prevent="submit">
          <div>
            <label for="login-email">E-Mail-Adresse</label>
            <input id="login-email" v-model="email" class="bc-input" type="email" autocomplete="username" required />
          </div>
          <div>
            <label for="login-password">Passwort</label>
            <input id="login-password" v-model="password" class="bc-input" type="password" autocomplete="current-password" required />
          </div>
          <button class="bc-button" type="submit" :disabled="busy">{{ busy ? 'Melde an …' : 'Anmelden' }}</button>
          <div class="rp-links"><RouterLink to="/password/forgot">Passwort vergessen?</RouterLink></div>
        </form>
      </div>
    </section>
  </AuthFrame>
</template>
