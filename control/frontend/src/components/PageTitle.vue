<script setup lang="ts">
defineProps<{ title: string; lead?: string }>()
</script>

<template>
  <div class="bc-page-head">
    <h1>{{ title }}</h1>
    <p v-if="lead">{{ lead }}</p>
    <slot />
  </div>
</template>
