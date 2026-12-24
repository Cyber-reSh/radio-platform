<script setup lang="ts">
import PageTitle from '@/components/PageTitle.vue'
import { session } from '@/session'
import NamePanel from './account/NamePanel.vue'
import PasskeysPanel from './account/PasskeysPanel.vue'
import PasswordPanel from './account/PasswordPanel.vue'
import SecondFactorPanel from './account/SecondFactorPanel.vue'
import SessionsPanel from './account/SessionsPanel.vue'
</script>

<template>
  <PageTitle title="Mein Konto" :lead="`${session.user?.name} · ${session.user?.email}`" />
  <div v-if="session.user?.second_factor.setup_required" class="bc-alert bc-alert--warn" role="status" data-testid="factor-required">
    <p class="bc-alert__title">Richte zuerst einen zweiten Faktor ein</p>
    <p>Betreiber brauchen auf dieser Plattform neben dem Passwort einen zweiten Faktor. Schalte ihn hier ein, danach sind alle Seiten wieder offen. Mit einem Passkey geht es auch: Richte ihn ein und melde dich damit neu an.</p>
  </div>
  <SecondFactorPanel />
  <PasskeysPanel />
  <PasswordPanel />
  <NamePanel />
  <SessionsPanel />
</template>
