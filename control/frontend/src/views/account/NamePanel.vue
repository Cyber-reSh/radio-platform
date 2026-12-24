<script setup lang="ts">
import { ref } from 'vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import { api } from '@/api'
import { describedBy } from '@/lib/fieldError'
import { useForm } from '@/lib/useForm'
import { session, setUser } from '@/session'
import type { Me } from '@/types'

const name = ref(session.user?.name ?? '')
const saved = ref(false)
const { busy, error, fields, run } = useForm()

async function save(): Promise<void> {
  saved.value = false
  const me = await run(() => api<Me>('PATCH', '/api/account', { name: name.value }))
  if (!me) return
  setUser(me)
  name.value = me.name
  saved.value = true
}
</script>

<template>
  <section class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Name</h2></div>
    <form data-testid="name-form" @submit.prevent="save">
      <div class="bc-panel__body">
        <ErrorAlert title="Name nicht gespeichert" :message="error" />
        <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p>Dein Name ist gespeichert.</p></div>
        <div class="bc-formgrid">
          <label for="account-name">Dein Name</label>
          <input id="account-name" v-model="name" class="bc-input" autocomplete="name" maxlength="120" required :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'account-name', 'account-name-hint')" />
          <FieldError for-id="account-name" :message="fields.name" />
          <p id="account-name-hint" class="bc-formgrid__hint" style="margin-top: 0">So erscheinst du im Team deines Senders und im Protokoll.</p>
        </div>
      </div>
      <div class="bc-panel__foot"><button class="bc-button" type="submit" :disabled="busy">Name speichern</button></div>
    </form>
  </section>
</template>
