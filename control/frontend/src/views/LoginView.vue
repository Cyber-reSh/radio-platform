<script setup lang="ts">
import { ref } from 'vue'
import { KeyRound } from '@lucide/vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { setUser } from '@/session'
import { passkeysSupported, requestPasskey } from '@/lib/passkeys'
import { safeRedirect } from '@/lib/redirect'
import { useForm } from '@/lib/useForm'
import type { Me, RequestOptionsJson } from '@/types'

const route = useRoute()
const router = useRouter()
const email = ref('')
const password = ref('')
const { busy, error, run } = useForm()
const withPasskey = passkeysSupported()

function submit(): Promise<void> {
  return login(() => api<Me>('POST', '/api/login', { email: email.value, password: password.value }, { allowUnauthorized: true }))
}

function loginWithPasskey(): Promise<void> {
  return login(async () => {
    const credential = await requestPasskey(await api<RequestOptionsJson>('POST', '/api/login/passkey/options', undefined, { allowUnauthorized: true }))
    return api<Me>('POST', '/api/login/passkey', { credential }, { allowUnauthorized: true })
  })
}

async function login(action: () => Promise<Me>): Promise<void> {
  const me = await run(action)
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
          <button v-if="withPasskey" class="bc-button bc-button--secondary" type="button" :disabled="busy" data-testid="passkey-login" @click="loginWithPasskey">
            <KeyRound aria-hidden="true" />Mit Passkey anmelden
          </button>
          <div class="rp-links"><RouterLink to="/password/forgot">Passwort vergessen?</RouterLink></div>
        </form>
      </div>
    </section>
  </AuthFrame>
</template>
