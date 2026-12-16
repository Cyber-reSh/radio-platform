<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api } from '@/api'
import { setUser } from '@/session'
import { useForm } from '@/lib/useForm'
import type { Me } from '@/types'

const router = useRouter()
const form = ref({ code: '', name: '', email: '', password: '' })
const { busy, error, fields, run } = useForm()

async function submit(): Promise<void> {
  const me = await run(() => api<Me>('POST', '/api/setup', form.value, { allowUnauthorized: true }))
  if (!me) return
  setUser(me)
  await router.push('/')
}
</script>

<template>
  <AuthFrame greeting="Willkommen.">
    <ErrorAlert title="Einrichtung nicht abgeschlossen" :message="error" />
    <section class="bc-panel">
      <div class="bc-panel__head"><h2 class="bc-panel__title">Ersteinrichtung</h2></div>
      <div class="bc-panel__body">
        <p style="margin-top: 0">
          Hier legst du das erste Betreiber-Konto an. Den Einrichtungscode zeigt der Server mit
          <code class="rp-mono">bin/console app:setup-code</code> im Container <code class="rp-mono">control</code> und beim Start im Serverlog.
        </p>
        <form class="rp-stack" @submit.prevent="submit">
          <div>
            <label for="setup-code">Einrichtungscode</label>
            <input id="setup-code" v-model="form.code" class="bc-input rp-mono" autocomplete="off" spellcheck="false" required :aria-invalid="!!fields.code" :aria-describedby="describedBy(fields.code, 'setup-code')" />
            <FieldError for-id="setup-code" :message="fields.code" />
          </div>
          <div>
            <label for="setup-name">Dein Name</label>
            <input id="setup-name" v-model="form.name" class="bc-input" autocomplete="name" required :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'setup-name')" />
            <FieldError for-id="setup-name" :message="fields.name" />
          </div>
          <div>
            <label for="setup-email">E-Mail-Adresse</label>
            <input id="setup-email" v-model="form.email" class="bc-input" type="email" autocomplete="email" required :aria-invalid="!!fields.email" :aria-describedby="describedBy(fields.email, 'setup-email')" />
            <FieldError for-id="setup-email" :message="fields.email" />
          </div>
          <div>
            <label for="setup-password">Passwort</label>
            <input id="setup-password" v-model="form.password" class="bc-input" type="password" autocomplete="new-password" required :aria-invalid="!!fields.password" :aria-describedby="describedBy(fields.password, 'setup-password', 'setup-password-hint')" />
            <FieldError for-id="setup-password" :message="fields.password" />
            <p id="setup-password-hint" class="rp-hint">Die Mindestlänge legt die Einstellung „Mindestlänge für Passwörter“ fest.</p>
          </div>
          <button class="bc-button" type="submit" :disabled="busy">{{ busy ? 'Lege an …' : 'Konto anlegen und anmelden' }}</button>
        </form>
      </div>
    </section>
  </AuthFrame>
</template>
