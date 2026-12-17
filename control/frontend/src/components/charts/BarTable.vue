<script setup lang="ts">
/**
 * Aufteilung als Tabelle mit Balken für den Anteil. Auf dem Handy zweizeilig: oben die Bezeichnung mit Balken,
 * darunter klein Hörstunden, Sitzungen und Anteil.
 */
export interface BarRow { key: string; label: string; share: number | null; cells: string[] }

defineProps<{ rows: BarRow[]; columns: string[]; caption: string }>()
</script>

<template>
  <div class="bc-table-wrap">
    <table class="bc-table rp-bars">
      <caption class="bc-sr">{{ caption }}</caption>
      <thead>
        <tr>
          <th>{{ columns[0] }}</th>
          <th v-for="column in columns.slice(1)" :key="column" class="bc-num bc-hide-narrow">{{ column }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.key">
          <td>
            <span class="bc-row-title">{{ row.label }}</span>
            <span class="rp-bar" aria-hidden="true"><span :style="{ width: `${Math.max(0, Math.min(100, row.share ?? 0))}%` }"></span></span>
            <span class="bc-row-sub bc-only-narrow">{{ row.cells.map((c, i) => `${columns[i + 1]} ${c}`).join(' · ') }}</span>
          </td>
          <td v-for="(cell, index) in row.cells" :key="index" class="bc-num bc-hide-narrow">{{ cell }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
