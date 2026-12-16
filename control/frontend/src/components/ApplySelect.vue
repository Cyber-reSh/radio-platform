<script setup lang="ts" generic="T extends string">
import { ref, watch, type Ref } from 'vue'

/*
 * Auswahl, die erst mit „Übernehmen“ speichert. Beim Durchblättern mit den Pfeiltasten (unter Windows ändert das den
 * Wert sofort) passiert so nichts, bis jemand die Änderung bestätigt.
 */
const props = defineProps<{ modelValue: T; options: { value: T; label: string }[]; label: string; disabled?: boolean; busy?: boolean }>()
const emit = defineEmits<{ apply: [value: T] }>()
const draft = ref(props.modelValue) as Ref<T>

watch(() => props.modelValue, (value) => (draft.value = value))
</script>

<template>
  <div class="rp-apply-select">
    <select v-model="draft" class="bc-select" :aria-label="label" :disabled="disabled || busy" @keydown.enter.prevent="draft !== modelValue && emit('apply', draft)">
      <option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option>
    </select>
    <template v-if="draft !== modelValue">
      <button class="bc-button" type="button" :disabled="busy" @click="emit('apply', draft)">Übernehmen<span class="bc-sr">: {{ label }}</span></button>
      <button class="bc-button bc-button--secondary" type="button" :disabled="busy" @click="draft = modelValue">Verwerfen<span class="bc-sr">: {{ label }}</span></button>
    </template>
  </div>
</template>
