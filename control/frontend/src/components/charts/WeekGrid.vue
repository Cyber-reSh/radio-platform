<script setup lang="ts">
import { computed } from 'vue'
import HourGrid, { type HourRow } from '@/components/charts/HourGrid.vue'
import { WEEKDAYS, formatConcurrent, hourSpan, type StatsRow } from '@/lib/stats'

/** Wochenraster: Wochentage in Zeilen, Stunden in Spalten, je dunkler, desto mehr gleichzeitige Hörer. Stunden ohne Wert bleiben leer. */
const props = defineProps<{ rows: StatsRow[]; title: string }>()

const cells = computed(() => {
  const grid = WEEKDAYS.map(() => Array.from({ length: 24 }, (): number | null => null))
  for (const row of props.rows) {
    if (row.weekday && row.hour !== undefined) grid[row.weekday - 1]![row.hour] = row.average_concurrent ?? null
  }

  return grid
})
const text = (value: number | null): string => value === null ? 'noch nicht erfasst' : formatConcurrent(value)
const gridRows = computed<HourRow[]>(() => cells.value.map((values, day) => ({
  key: WEEKDAYS[day]!, label: WEEKDAYS[day]!.slice(0, 2), values, texts: values.map(text),
  titles: values.map((value, hour) => `${WEEKDAYS[day]}, ${hourSpan(hour)}: ${text(value)}`),
})))
const strongest = computed(() => {
  const all = cells.value.flatMap((hours, day) => hours.map((value, hour) => ({ day, hour, value: value ?? 0 })))
  return all.filter((c) => c.value > 0).sort((a, b) => b.value - a.value).slice(0, 3)
})
</script>

<template>
  <figure class="rp-week">
    <HourGrid :rows="gridRows" :caption="`${title}: gleichzeitige Hörer im Durchschnitt je Wochentag und Stunde`" head="Wochentag" />
    <figcaption v-if="strongest.length" class="rp-hint">
      Stärkste Stunden: {{ strongest.map((c) => `${WEEKDAYS[c.day]} ${hourSpan(c.hour)} (${formatConcurrent(c.value)})`).join(', ') }}.
    </figcaption>
  </figure>
</template>
