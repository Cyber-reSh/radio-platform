<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { INCOMPLETE_LINK, linkToken, linkTokenHeaders } from '@/lib/linkToken'
import { setUser } from '@/session'
import { useForm } from '@/lib/useForm'
import type { Me } from '@/types'

interface InvitationInfo { email: string; station: string | null; role_label: string; invited_by: string; expires_at: string }

const route = useRoute()
const router = useRouter()
const info = ref<InvitationInfo | null>(null)
const loadError = ref<string | null>(null)
const name = ref('')
const password = ref('')
const { busy, error, run } = useForm()
const token = linkToken(route)

onMounted(async () => {
  if (!token) {
    loadError.value = INCOMPLETE_LINK
    return
  }
  try {
    info.value = await api<InvitationInfo>('GET', '/api/invitation', undefined, { allowUnauthorized: true, headers: linkTokenHeaders(token) })
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

async function submit(): Promise<void> {
  const me = await run(() => api<Me>('POST', '/api/invitation/accept', { name: name.value, password: password.value }, { allowUnauthorized: true, headers: linkTokenHeaders(token ?? '') }))
  if (!me) return
  setUser(me)
  await router.push('/')
}
</script>

<template>
  <AuthFrame greeting="Moin.">
    <ErrorAlert title="Einladung nicht gefunden" :message="loadError" />
    <ErrorAlert :message="error" />
    <section v-if="info" class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Einladung annehmen</h2></div>
      <div class="bc-panel__body">
        <p style="margin-top: 0">
          {{ info.invited_by }} lädt dich ein{{ info.station ? ` ins Team von ${info.station}` : ' in den Betrieb' }}. Deine Rolle: {{ info.role_label }}.
          Dein Konto läuft auf <strong>{{ info.email }}</strong>.
        </p>
        <form class="rp-stack" @submit.prevent="submit">
          <div>
            <label for="invite-name">Dein Name</label>
            <input id="invite-name" v-model="name" class="bc-input" autocomplete="name" required />
          </div>
          <div>
            <label for="invite-password">Passwort</label>
            <input id="invite-password" v-model="password" class="bc-input" type="password" autocomplete="new-password" required />
          </div>
          <button class="bc-button" type="submit" :disabled="busy">Konto anlegen</button>
        </form>
      </div>
    </section>
  </AuthFrame>
</template>
