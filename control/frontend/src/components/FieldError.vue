<script setup lang="ts">
/**
 * Fehler zu einem Feld, direkt darunter. Das Feld verweist mit `aria-describedby` (siehe `describedBy`) auf diese Meldung.
 * `announce` liest die Meldung sofort vor; nur dort setzen, wo kein Hinweis über dem Formular sie schon meldet.
 */
defineProps<{ forId: string; message?: string | null; announce?: boolean }>()
</script>

<template>
  <p v-if="message" :id="`${forId}-error`" class="bc-field-error" :role="announce ? 'alert' : undefined" data-testid="field-error">{{ message }}</p>
</template>
