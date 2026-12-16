<script setup lang="ts">
import { RouterLink } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
</script>

<template>
  <PageTitle title="Seite nicht gefunden" lead="Diese Adresse gibt es in der Oberfläche nicht. Vielleicht ist der Link alt oder unvollständig." />
  <RouterLink class="bc-button" to="/">Zur Übersicht</RouterLink>
</template>
