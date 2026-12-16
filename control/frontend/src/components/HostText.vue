<script setup lang="ts">
// Domains und Adressen brechen nur nach Punkt, Doppelpunkt oder Schrägstrich um, nie mitten im Wort.
import { computed } from 'vue'
import { breakParts } from '@/lib/hosts'

const props = defineProps<{ text: string }>()
const parts = computed(() => breakParts(props.text))
</script>

<template>
  <span class="rp-mono rp-host" :title="text"><template v-for="(part, index) in parts" :key="index">{{ part }}<wbr v-if="index < parts.length - 1" /></template></span>
</template>
