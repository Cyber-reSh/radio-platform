<script setup lang="ts">
import { computed } from 'vue'
import { session } from '@/session'

/**
 * Bestätigung für Meldungen, die eine Mail ankündigen. Der Hinweis auf den Spam-Ordner kommt mit der Meldung
 * der API; fehlt er (ältere Meldung, eigener Text), hängt dieser Baustein ihn an.
 */
const props = defineProps<{ title: string; message: string | null }>()
const text = computed(() => {
  if (!props.message) return null
  const spamFolderNotice = session.meta?.spam_folder_notice ?? 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.'

  return props.message.includes(spamFolderNotice) ? props.message : `${props.message} ${spamFolderNotice}`
})
</script>

<template>
  <div v-if="text" class="bc-alert bc-alert--ok" role="status">
    <p class="bc-alert__title">{{ title }}</p>
    <p>{{ text }}</p>
  </div>
</template>
