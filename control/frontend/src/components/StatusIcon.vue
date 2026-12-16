<script setup lang="ts">
import { computed } from 'vue'
import { CircleCheck, TriangleAlert, OctagonX, CircleMinus } from '@lucide/vue'
import type { State } from '@/types'

const props = defineProps<{ state: State; label: string; showLabel?: boolean }>()
const icon = computed(() => ({ ok: CircleCheck, warn: TriangleAlert, error: OctagonX, off: CircleMinus })[props.state])
</script>

<template>
  <span :class="['rp-status', `rp-status--${state}`]" :title="label">
    <component :is="icon" aria-hidden="true" />
    <span v-if="showLabel" class="rp-status__text">{{ label }}</span>
    <span v-else class="bc-sr">{{ label }}</span>
  </span>
</template>
