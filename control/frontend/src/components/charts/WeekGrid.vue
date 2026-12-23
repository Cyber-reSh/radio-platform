<script setup lang="ts">
import { computed } from 'vue'
import { WEEKDAYS, formatConcurrent, type StatsRow } from '@/lib/stats'

/** Wochenraster: Wochentage in Zeilen, Stunden in Spalten, je dunkler, desto mehr gleichzeitige Hörer. Stunden ohne Wert bleiben leer. */
const props = defineProps<{ rows: StatsRow[]; title: string }>()

const cells = computed(() => {
  const grid = WEEKDAYS.map(() => Array.from({ length: 24 }, (): number | null => null))
  for (const row of props.rows) {
    if (row.weekday && row.hour !== undefined) grid[row.weekday - 1]![row.hour] = row.average_concurrent ?? null
  }

  return grid
})
const max = computed(() => Math.max(0, ...cells.value.flat().map((value) => value ?? 0)))
const strongest = computed(() => {
  const all = cells.value.flatMap((hours, day) => hours.map((value, hour) => ({ day, hour, value: value ?? 0 })))
  return all.filter((c) => c.value > 0).sort((a, b) => b.value - a.value).slice(0, 3)
})
const text = (value: number | null): string => value === null ? 'noch nicht erfasst' : formatConcurrent(value)
const span = (hour: number): string => `${String(hour).padStart(2, '0')}–${String((hour + 1) % 24).padStart(2, '0')} Uhr`
</script>

<template>
  <figure class="rp-week">
    <div class="rp-week__scroll">
      <table class="rp-week__grid">
        <caption class="bc-sr">{{ title }}: gleichzeitige Hörer im Durchschnitt je Wochentag und Stunde</caption>
        <thead>
          <tr><th scope="col"><span class="bc-sr">Wochentag</span></th><th v-for="hour in 24" :key="hour" scope="col"><span :class="{ 'bc-sr': (hour - 1) % 6 !== 0 }">{{ String(hour - 1).padStart(2, '0') }}</span></th></tr>
        </thead>
        <tbody>
          <tr v-for="(hours, day) in cells" :key="day">
            <th scope="row">{{ WEEKDAYS[day]!.slice(0, 2) }}</th>
            <td v-for="(value, hour) in hours" :key="hour" :title="`${WEEKDAYS[day]}, ${span(hour)}: ${text(value)}`">
              <span v-if="value === null" class="rp-week__cell rp-week__cell--empty" aria-hidden="true"></span>
              <span v-else class="rp-week__cell" :style="{ opacity: max > 0 ? 0.1 + 0.9 * (value / max) : 0.1 }" aria-hidden="true"></span>
              <span class="bc-sr">{{ text(value) }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <figcaption v-if="strongest.length" class="rp-hint">
      Stärkste Stunden: {{ strongest.map((c) => `${WEEKDAYS[c.day]} ${span(c.hour)} (${formatConcurrent(c.value)})`).join(', ') }}.
    </figcaption>
  </figure>
</template>
