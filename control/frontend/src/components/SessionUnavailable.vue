<script setup lang="ts">
import AuthFrame from '@/components/AuthFrame.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { retrySession, session } from '@/session'
</script>

<template>
  <AuthFrame greeting="Einen Moment.">
    <ErrorAlert title="Die Plattform antwortet gerade nicht" :message="session.error" />
    <p>Das passiert zum Beispiel während eines Neustarts. Warte einen Moment und lade die Seite dann neu.</p>
    <button class="bc-button" type="button" @click="retrySession">Seite neu laden</button>
  </AuthFrame>
</template>
