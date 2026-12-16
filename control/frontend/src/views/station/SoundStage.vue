<script setup lang="ts">
import { computed, ref } from 'vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { formatValue, stageParameters, type SoundParameter, type SoundStageInfo, type SoundValue, type SoundValues } from '@/lib/sound'

const props = defineProps<{ stage: SoundStageInfo; parameters: SoundParameter[]; draft: SoundValues; onAir: SoundValues; canEdit: boolean }>()
const emit = defineEmits<{ change: [key: string, value: SoundValue] }>()
const showAdvanced = ref(false)

const all = computed(() => stageParameters(props.parameters, props.stage.key))
const toggle = computed(() => all.value.find((p) => p.key === `${props.stage.key}_enabled`) ?? null)
const sliders = computed(() => all.value.filter((p) => p.type === 'float' && (showAdvanced.value || !p.advanced)))
const hasAdvanced = computed(() => all.value.some((p) => p.advanced))
const enabled = computed(() => toggle.value === null || props.draft[toggle.value.key] === true)
const changed = computed(() => all.value.some((p) => props.draft[p.key] !== props.onAir[p.key]))

function onSlide(parameter: SoundParameter, event: Event): void {
  emit('change', parameter.key, Number((event.target as HTMLInputElement).value))
}
</script>

<template>
  <section class="rp-sound-stage" :class="{ 'rp-sound-stage--off': !enabled }" :aria-labelledby="`stage-${stage.key}`" :data-testid="`stage-${stage.key}`">
    <header class="rp-sound-stage__head">
      <h4 :id="`stage-${stage.key}`" class="rp-subtitle">{{ stage.label }}</h4>
      <StatusIcon v-if="changed" state="warn" label="Im Entwurf geändert, noch nicht auf Sendung" :data-testid="`stage-${stage.key}-changed`" />
      <SwitchField
        v-if="toggle"
        :model-value="enabled"
        :label="`${stage.label} an`"
        :disabled="!canEdit"
        :data-testid="`toggle-${stage.key}`"
        @update:model-value="(value: boolean) => emit('change', toggle!.key, value)"
      />
    </header>
    <p class="rp-hint">{{ stage.description }}</p>
    <div v-if="sliders.length" class="rp-sound-stage__controls">
      <div v-for="parameter in sliders" :key="parameter.key" class="rp-slider">
        <label :for="`sound-${parameter.key}`" class="rp-slider__label">
          <span>{{ parameter.label }}</span>
          <output :for="`sound-${parameter.key}`" class="rp-mono" :data-testid="`value-${parameter.key}`">{{ formatValue(parameter, draft[parameter.key] ?? parameter.default) }}</output>
        </label>
        <input
          :id="`sound-${parameter.key}`"
          type="range"
          class="rp-slider__input"
          :min="parameter.min ?? 0"
          :max="parameter.max ?? 1"
          :step="parameter.step ?? 'any'"
          :value="Number(draft[parameter.key] ?? parameter.default)"
          :disabled="!canEdit || !enabled"
          :aria-describedby="`sound-${parameter.key}-hint`"
          :data-testid="`slider-${parameter.key}`"
          @input="onSlide(parameter, $event)"
        />
        <p :id="`sound-${parameter.key}-hint`" class="rp-hint">
          {{ parameter.description }}
          <template v-if="draft[parameter.key] !== onAir[parameter.key]"> Auf Sendung: {{ formatValue(parameter, onAir[parameter.key] ?? parameter.default) }}.</template>
        </p>
      </div>
    </div>
    <button v-if="hasAdvanced" type="button" class="bc-button bc-button--secondary rp-sound-stage__more" :aria-expanded="showAdvanced" @click="showAdvanced = !showAdvanced">
      {{ showAdvanced ? 'Weniger Regler' : 'Alle Regler' }}
    </button>
  </section>
</template>
