<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { INCOMPLETE_LINK, linkToken, linkTokenHeaders } from '@/lib/linkToken'
import { passkeysSupported } from '@/lib/passkeys'
import { session, setUser } from '@/session'
import type { Me, Passkey } from '@/types'

const route = useRoute()
const router = useRouter()
const error = ref<string | null>(null)
const next = computed(() => (session.user ? { to: '/', label: 'Zur Übersicht' } : { to: '/login', label: 'Zur Anmeldung' }))

/** Wer noch keinen Passkey hat, landet dort, wo sich einer einrichten lässt; danach braucht es keinen Link mehr. */
async function landingPage(): Promise<string> {
  if (!passkeysSupported()) return '/'
  try {
    return (await api<{ passkeys: Passkey[] }>('GET', '/api/passkeys')).passkeys.length === 0 ? '/account' : '/'
  } catch {
    // Die Anmeldung steht; ohne die Liste geht es einfach zur Übersicht.
    return '/'
  }
}

onMounted(async () => {
  const token = linkToken(route)
  if (!token) {
    error.value = INCOMPLETE_LINK
    return
  }
  try {
    setUser(await api<Me>('POST', '/api/login/link', undefined, { allowUnauthorized: true, headers: linkTokenHeaders(token) }))
  } catch (e) {
    error.value = errorMessage(e)
    return
  }
  // Ersetzt die Adresse, damit der verbrauchte Link nicht im Verlauf stehen bleibt.
  await router.replace(await landingPage())
})
</script>

<template>
  <AuthFrame>
    <ErrorAlert title="Anmeldung fehlgeschlagen" :message="error" />
    <RouterLink v-if="error" class="bc-button" :to="next.to" data-testid="login-link-next">{{ next.label }}</RouterLink>
    <p v-else class="rp-loading" role="status">Melde dich an …</p>
  </AuthFrame>
</template>
