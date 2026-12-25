<script setup lang="ts">
import { computed } from 'vue'

/** Text mit Mailadresse: bricht auf schmalen Seiten hinter @, Punkt oder Bindestrich um. */
const props = defineProps<{ text: string }>()
const parts = computed(() => (props.text.includes('@') ? props.text.split(/(?<=[@.-])/) : [props.text]))
</script>

<template>
  <span class="rp-address"><template v-for="(part, index) in parts" :key="index">{{ part }}<wbr v-if="index < parts.length - 1" /></template></span>
</template>

<style scoped>
.rp-address { min-width: 0; overflow-wrap: anywhere; }
</style>
