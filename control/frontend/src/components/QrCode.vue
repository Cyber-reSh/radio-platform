<script setup lang="ts">
import { computed } from 'vue'
import { encode } from 'uqr'

const props = defineProps<{ value: string; label: string }>()

/** Rand in Punkten; mit weniger als vier erkennen manche Kameras den Code nicht (ISO/IEC 18004). */
const QUIET_ZONE = 4
const code = computed(() => encode(props.value, { ecc: 'M', border: QUIET_ZONE }))
const path = computed(() => code.value.data.flatMap((row, y) => row.flatMap((dark, x) => (dark ? [`M${x} ${y}h1v1h-1z`] : []))).join(''))
</script>

<template>
  <svg class="rp-qr" :viewBox="`0 0 ${code.size} ${code.size}`" role="img" shape-rendering="crispEdges" data-testid="qr-code">
    <title>{{ label }}</title>
    <path :d="path" />
  </svg>
</template>

<style scoped>
/* Auch in der dunklen Darstellung dunkel auf hell: Umgekehrte Codes lesen viele Kameras nicht. */
.rp-qr { display: block; width: min(100%, 13rem); height: auto; border-radius: var(--bc-radius-sm); background: #fff; fill: #111; }
</style>
