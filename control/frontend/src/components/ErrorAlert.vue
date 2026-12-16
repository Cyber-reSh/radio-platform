<script setup lang="ts">
defineProps<{ title?: string; message: string | null }>()
</script>

<template>
  <div v-if="message" class="bc-alert bc-alert--bad" role="alert">
    <p class="bc-alert__title">{{ title ?? 'Das hat nicht geklappt' }}</p>
    <p>{{ message }}</p>
  </div>
</template>
