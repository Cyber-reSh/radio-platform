<script setup lang="ts">
import { ref, watch } from 'vue'
import { Music } from '@lucide/vue'

/** Cover neben einem Titel. Ohne Bild, oder wenn es nicht lädt, steht dort ein Notensymbol in gleicher Größe. */
const props = withDefaults(defineProps<{ url: string | null | undefined; size?: 'small' | 'large' }>(), { size: 'small' })
const failed = ref(false)
watch(() => props.url, () => { failed.value = false })
</script>

<template>
  <span :class="['rp-cover', `rp-cover--${size}`]" aria-hidden="true">
    <img v-if="url && !failed" :src="url" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" data-testid="cover" @error="failed = true">
    <Music v-else data-testid="cover-placeholder" />
  </span>
</template>
