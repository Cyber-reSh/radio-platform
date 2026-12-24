<script setup lang="ts">
import { nextTick, ref } from 'vue'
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
const code = ref('')
/** Das Passwort stimmt, jetzt fehlt noch der Code des zweiten Faktors. */
const needsCode = ref(false)
const withRecoveryCode = ref(false)
const { busy, error, code: errorCode, run } = useForm()
const withPasskey = passkeysSupported()

async function submit(): Promise<void> {
  const credentials = { email: email.value, password: password.value, ...(needsCode.value ? { code: code.value } : {}) }
  await login(() => api<Me>('POST', '/api/login', credentials, { allowUnauthorized: true }))
  if (errorCode.value === 'second_factor_required') {
    error.value = null
    needsCode.value = true
  }
  if (needsCode.value && errorCode.value) {
    code.value = ''
    await focus('login-code')
  }
}

async function focus(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

async function toggleRecoveryCode(): Promise<void> {
  withRecoveryCode.value = !withRecoveryCode.value
  code.value = ''
  await focus('login-code')
}

async function back(): Promise<void> {
  needsCode.value = false
  withRecoveryCode.value = false
  code.value = ''
  password.value = ''
  error.value = null
  await focus('login-password')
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
      <div class="bc-panel__head"><h2 class="bc-panel__title">{{ needsCode ? 'Code eingeben' : 'Anmelden' }}</h2></div>
      <div class="bc-panel__body">
        <form v-if="needsCode" class="rp-stack" @submit.prevent="submit">
          <div>
            <label for="login-code">{{ withRecoveryCode ? 'Wiederherstellungscode' : 'Code aus der App' }}</label>
            <input id="login-code" v-model="code" class="bc-input" :inputmode="withRecoveryCode ? 'text' : 'numeric'" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="40" required aria-describedby="login-code-hint" />
            <p id="login-code-hint" class="rp-hint">{{ withRecoveryCode ? 'Einer der Codes, die du beim Einrichten gespeichert hast. Jeder gilt ein Mal. Hast du keinen mehr, wende dich an den Betreiber der Plattform.' : 'Deine Authenticator-App zeigt ihn an, er wechselt alle 30 Sekunden.' }}</p>
          </div>
          <button class="bc-button" type="submit" :disabled="busy">{{ busy ? 'Melde an …' : 'Anmelden' }}</button>
          <div class="rp-links">
            <button class="rp-textbutton" type="button" data-testid="login-back" @click="back">Zurück</button>
            <button class="rp-textbutton" type="button" data-testid="use-recovery-code" @click="toggleRecoveryCode">{{ withRecoveryCode ? 'Code aus der App nehmen' : 'Telefon nicht zur Hand?' }}</button>
          </div>
        </form>
        <form v-else class="rp-stack" @submit.prevent="submit">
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
