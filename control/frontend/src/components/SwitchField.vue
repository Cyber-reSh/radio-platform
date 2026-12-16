<script setup lang="ts">
defineProps<{ label: string; disabled?: boolean }>()
const model = defineModel<boolean>({ required: true })
</script>

<template>
  <label class="bc-switch">
    <input v-model="model" type="checkbox" :disabled="disabled" />
    <span class="bc-switch__track"></span>
    <span class="bc-sr">{{ label }}</span>
  </label>
</template>
