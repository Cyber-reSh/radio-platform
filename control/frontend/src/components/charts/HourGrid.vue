<script setup lang="ts">
import { computed } from 'vue'

/**
 * Raster mit 24 Stunden je Zeile: je kräftiger die Farbe, desto höher der Wert. Mit scale „row“ steht die kräftigste
 * Zelle für die stärkste Stunde ihrer Zeile, sonst für den höchsten Wert im Raster. Zellen ohne Wert (null) bleiben leer.
 */
export interface HourRow { key: string; label: string; values: (number | null)[]; titles: string[]; texts: string[] }

const props = defineProps<{ rows: HourRow[]; caption: string; head: string; scale?: 'all' | 'row'; wide?: boolean }>()

const peak = (values: (number | null)[]): number => Math.max(0, ...values.map((value) => value ?? 0))
const max = computed(() => peak(props.rows.flatMap((row) => row.values)))
function opacity(row: HourRow, value: number): number {
  const top = props.scale === 'row' ? peak(row.values) : max.value

  return top > 0 ? 0.1 + 0.9 * (value / top) : 0.1
}
</script>

<template>
  <div class="rp-week__scroll">
    <table class="rp-week__grid" :class="{ 'rp-week__grid--wide': wide }">
      <caption class="bc-sr">{{ caption }}</caption>
      <thead>
        <tr><th scope="col"><span class="bc-sr">{{ head }}</span></th><th v-for="hour in 24" :key="hour" scope="col"><span :class="{ 'bc-sr': (hour - 1) % 6 !== 0 }">{{ String(hour - 1).padStart(2, '0') }}</span></th></tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.key">
          <th scope="row" :title="wide ? row.label : undefined">{{ row.label }}</th>
          <td v-for="(value, hour) in row.values" :key="hour" :title="row.titles[hour]">
            <span v-if="value === null" class="rp-week__cell rp-week__cell--empty" aria-hidden="true"></span>
            <span v-else class="rp-week__cell" :style="{ opacity: opacity(row, value) }" aria-hidden="true"></span>
            <span class="bc-sr">{{ row.texts[hour] }}</span>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
