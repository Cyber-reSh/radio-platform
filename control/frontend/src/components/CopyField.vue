<script setup lang="ts">
import { ref } from 'vue'
import { Copy, Check } from '@lucide/vue'

const props = defineProps<{ value: string; label: string }>()
const copied = ref(false)

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(props.value)
    copied.value = true
    setTimeout(() => (copied.value = false), 1500)
  } catch {
    // Ohne Freigabe der Zwischenablage bleibt der Wert markierbar.
  }
}
</script>

<template>
  <span class="rp-copy">
    <code>{{ value }}</code>
    <button class="bc-button bc-button--icon" type="button" :title="`${label} kopieren`" @click="copy">
      <Check v-if="copied" aria-hidden="true" />
      <Copy v-else aria-hidden="true" />
      <span class="bc-sr">{{ copied ? `${label} kopiert` : `${label} kopieren` }}</span>
    </button>
  </span>
</template>
