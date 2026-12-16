<script setup lang="ts">
defineOptions({ inheritAttrs: false })
const props = defineProps<{ modelValue: boolean; label: string; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()

/*
 * Der Schalter zeigt immer den Wert, den die Seite hält. Lehnt sie die Änderung ab (Rückfrage abgebrochen, Fehler beim
 * Speichern), springt er zurück; nimmt sie sie an, folgt er dem neuen Wert.
 */
function onChange(event: Event): void {
  const input = event.target as HTMLInputElement
  emit('update:modelValue', input.checked)
  input.checked = props.modelValue
}
</script>

<template>
  <label class="bc-switch">
    <input v-bind="$attrs" type="checkbox" :checked="modelValue" :disabled="disabled" @change="onChange" />
    <span class="bc-switch__track"></span>
    <span class="bc-sr">{{ label }}</span>
  </label>
</template>
