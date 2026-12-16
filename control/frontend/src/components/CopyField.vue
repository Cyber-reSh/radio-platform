<script setup lang="ts">
import { ref } from 'vue'
import { Copy, Check, Eye, EyeOff } from '@lucide/vue'

/** `secret` verdeckt den Wert, bis jemand ihn anzeigen lässt; Kopieren nimmt immer den echten Wert. */
const props = defineProps<{ value: string; label: string; secret?: boolean }>()
const copied = ref(false)
const revealed = ref(false)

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
    <code v-if="secret && !revealed" class="rp-copy__masked" data-testid="copy-masked">••••••••••••</code>
    <code v-else>{{ value }}</code>
    <button v-if="secret" class="bc-button bc-button--icon" type="button" :title="revealed ? `${label} verbergen` : `${label} anzeigen`" :aria-pressed="revealed" @click="revealed = !revealed">
      <EyeOff v-if="revealed" aria-hidden="true" />
      <Eye v-else aria-hidden="true" />
      <span class="bc-sr">{{ revealed ? `${label} verbergen` : `${label} anzeigen` }}</span>
    </button>
    <button class="bc-button bc-button--icon" type="button" :title="`${label} kopieren`" @click="copy">
      <Check v-if="copied" aria-hidden="true" />
      <Copy v-else aria-hidden="true" />
      <span class="bc-sr">{{ copied ? `${label} kopiert` : `${label} kopieren` }}</span>
    </button>
  </span>
</template>
