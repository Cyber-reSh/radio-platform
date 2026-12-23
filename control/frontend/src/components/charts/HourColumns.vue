<script setup lang="ts">
import { computed } from 'vue'
import { axisCeiling, axisLabel, formatConcurrent, formatDuration, formatInt, hourSpan, type HabitHour } from '@/lib/stats'

/** Säulen je Stunde des Tages: gleichzeitige Hörer im Durchschnitt. Nicht erfasste Stunden bleiben leer; alle Werte stehen auch als Tabelle da. */
const props = defineProps<{ hours: HabitHour[]; title: string }>()

const ceiling = computed(() => axisCeiling(Math.max(0, ...props.hours.map((h) => h.average_concurrent ?? 0))))
const ticks = computed(() => [1, 0.5, 0].map((part) => ({ part, label: axisLabel(ceiling.value * part) })))
const sessionsBegun = (count: number | null): string => count === 1 ? '1 Sitzung begonnen' : `${formatInt(count)} Sitzungen begonnen`
function describe(hour: HabitHour): string {
  if (hour.average_concurrent === null) return `${hourSpan(hour.hour)}: noch nicht erfasst`
  const typical = hour.typical_duration_seconds === null ? '' : `, typische Hördauer ${formatDuration(hour.typical_duration_seconds)}`

  return `${hourSpan(hour.hour)}: ${formatConcurrent(hour.average_concurrent)} gleichzeitig, ${sessionsBegun(hour.sessions)}${typical}`
}
</script>

<template>
  <figure class="rp-chart">
    <div class="rp-hours" role="img" :aria-label="`${title}. Alle Werte stehen darunter als Tabelle.`">
      <div class="rp-hours__axis" aria-hidden="true"><span v-for="tick in ticks" :key="tick.part" :style="{ bottom: `${tick.part * 100}%` }">{{ tick.label }}</span></div>
      <div class="rp-hours__plot">
        <span v-for="tick in ticks" :key="tick.part" class="rp-hours__line" :style="{ bottom: `${tick.part * 100}%` }"></span>
        <div v-for="hour in hours" :key="hour.hour" class="rp-hours__slot" :title="describe(hour)">
          <span v-if="hour.average_concurrent !== null" class="rp-hours__bar" :style="{ height: `${(100 * hour.average_concurrent) / ceiling}%` }"></span>
        </div>
      </div>
      <div class="rp-hours__labels" aria-hidden="true"><span v-for="hour in [0, 6, 12, 18]" :key="hour">{{ String(hour).padStart(2, '0') }} Uhr</span></div>
    </div>
    <details class="rp-chart-data">
      <summary>Werte als Tabelle</summary>
      <div class="bc-table-wrap">
        <table class="bc-table">
          <thead><tr><th>Uhrzeit</th><th class="bc-num">Gleichzeitig</th><th class="bc-num bc-hide-narrow">Sitzungen begonnen</th><th class="bc-num bc-hide-narrow">Typische Hördauer</th></tr></thead>
          <tbody>
            <tr v-for="hour in hours" :key="hour.hour">
              <td>
                {{ hourSpan(hour.hour) }}
                <span class="bc-row-sub bc-only-narrow">{{ sessionsBegun(hour.sessions) }} · typisch {{ formatDuration(hour.typical_duration_seconds) }}</span>
              </td>
              <td class="bc-num">{{ formatConcurrent(hour.average_concurrent) }}</td>
              <td class="bc-num bc-hide-narrow">{{ formatInt(hour.sessions) }}</td>
              <td class="bc-num bc-hide-narrow">{{ formatDuration(hour.typical_duration_seconds) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </details>
  </figure>
</template>
