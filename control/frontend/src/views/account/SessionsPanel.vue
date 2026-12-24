<script setup lang="ts">
import { ref } from 'vue'
import { LogOut } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { confirmAction } from '@/lib/confirm'
import { useForm } from '@/lib/useForm'

const message = ref<string | null>(null)
const { busy, error, run } = useForm()

async function endOthers(): Promise<void> {
  message.value = null
  const ok = await confirmAction({
    title: 'Auf anderen Geräten abmelden?',
    lines: ['Alle anderen Browser und Geräte, auf denen du angemeldet bist, brauchen danach eine neue Anmeldung. Hier bleibst du angemeldet.'],
    confirmLabel: 'Andere abmelden',
  })
  if (!ok) return
  message.value = (await run(() => api<{ message: string }>('DELETE', '/api/account/other-sessions')))?.message ?? null
}
</script>

<template>
  <section class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Andere Sitzungen</h2></div>
    <div class="bc-panel__body">
      <ErrorAlert title="Andere Sitzungen laufen weiter" :message="error" />
      <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>
      <p style="margin: 0">Hast du dich an einem fremden Rechner angemeldet oder ein Gerät verloren? Damit endet dort der Zugang.</p>
    </div>
    <div class="bc-panel__foot">
      <button class="bc-button bc-button--secondary" type="button" :disabled="busy" data-testid="end-sessions" @click="endOthers"><LogOut aria-hidden="true" />Auf anderen Geräten abmelden</button>
    </div>
  </section>
</template>
