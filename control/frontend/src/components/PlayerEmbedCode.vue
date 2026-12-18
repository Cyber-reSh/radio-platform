<script setup lang="ts">
import { computed } from 'vue'
import { embedCodes } from '@/lib/players'
import type { PlayersResponse, PlayerWidget } from '@/types'

const props = defineProps<{ player: PlayerWidget; embed: PlayersResponse['embed'] }>()
const codes = computed(() => embedCodes(props.player, props.embed))
const copied = defineModel<string | null>('copied', { default: null })

async function copy(key: string, value: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(value)
    copied.value = key
    setTimeout(() => { if (copied.value === key) copied.value = null }, 1500)
  } catch {
    // Ohne Freigabe der Zwischenablage bleibt der Code im Feld markierbar.
  }
}

const variants = computed(() => [
  { key: 'current', title: 'Immer aktuell', hint: 'Lädt die jeweils neueste Fassung des Players. Für die meisten Seiten richtig.', code: codes.value.current },
  ...(codes.value.pinned ? [{ key: 'pinned', title: 'Feste Version', hint: `Bleibt bei Version ${props.embed.version} und prüft die Datei per Prüfsumme. Für Seiten mit strenger Sicherheitsrichtlinie; neue Funktionen kommen erst mit neuem Code.`, code: codes.value.pinned }] : []),
  { key: 'popup', title: 'Popup-Link', hint: 'Ein Link, der den Player im eigenen Fenster öffnet. Passt in Menüs und Textstellen.', code: codes.value.popup },
])
</script>

<template>
  <div class="rp-embed" data-testid="embed-code">
    <div v-for="variant in variants" :key="variant.key" class="rp-embed__variant">
      <div class="rp-embed__head">
        <h4 class="rp-embed__title">{{ variant.title }}</h4>
        <button class="bc-button bc-button--secondary" type="button" :data-testid="`copy-${variant.key}`" @click="copy(variant.key, variant.code)">
          {{ copied === variant.key ? 'Kopiert' : 'Code kopieren' }}
        </button>
      </div>
      <p class="rp-hint">{{ variant.hint }}</p>
      <textarea class="bc-input rp-mono rp-embed__code" readonly rows="3" :aria-label="`Einbettungscode: ${variant.title}`" :value="variant.code" :data-testid="`code-${variant.key}`" @focus="($event.target as HTMLTextAreaElement).select()"></textarea>
    </div>
  </div>
</template>
