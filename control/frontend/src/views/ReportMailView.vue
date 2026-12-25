<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { INCOMPLETE_LINK, linkToken, linkTokenHeaders } from '@/lib/linkToken'
import { useForm } from '@/lib/useForm'

/** Mediadaten ab- und wieder anmelden, ohne Konto, über den Link am Ende der Monatsmail. */
interface Subscription { station: string; email: string; subscribed: boolean }

const route = useRoute()
const subscription = ref<Subscription | null>(null)
const loadError = ref<string | null>(null)
const { busy, error, run } = useForm()
const token = linkToken(route)

onMounted(async () => {
  if (!token) {
    loadError.value = INCOMPLETE_LINK
    return
  }
  try {
    subscription.value = await api<Subscription>('GET', '/api/report-mail', undefined, { allowUnauthorized: true, headers: linkTokenHeaders(token) })
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

async function change(subscribed: boolean): Promise<void> {
  const result = await run(() => api<Subscription>('PUT', '/api/report-mail', { subscribed }, { allowUnauthorized: true, headers: linkTokenHeaders(token ?? '') }))
  if (result) subscription.value = result
}
</script>

<template>
  <AuthFrame greeting="Moin.">
    <ErrorAlert title="Abmelden nicht möglich" :message="loadError" />
    <ErrorAlert title="Nicht gespeichert" :message="error" />
    <section v-if="subscription" class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Mediadaten per Mail</h2></div>
      <div class="bc-panel__body rp-stack">
        <template v-if="subscription.subscribed">
          <p style="margin: 0"><strong>{{ subscription.email }}</strong> bekommt jeden Monat die Mediadaten von {{ subscription.station }}.</p>
          <div class="rp-actions"><button class="bc-button" type="button" data-testid="unsubscribe" :disabled="busy" @click="change(false)">Abmelden</button></div>
        </template>
        <template v-else>
          <p style="margin: 0" role="status"><strong>{{ subscription.email }}</strong> ist abgemeldet und bekommt keine Mediadaten von {{ subscription.station }} mehr.</p>
          <div class="rp-actions"><button class="bc-button bc-button--secondary" type="button" data-testid="resubscribe" :disabled="busy" @click="change(true)">Wieder anmelden</button></div>
        </template>
      </div>
    </section>
  </AuthFrame>
</template>
