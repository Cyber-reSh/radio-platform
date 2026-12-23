<script setup lang="ts">
import { computed, useId } from 'vue'

/**
 * Verlauf als Linie mit Fläche; ohne Wert (null) bleibt eine Lücke. Die Werte stehen zusätzlich als Tabelle unter „Werte
 * als Tabelle“.
 */
export interface LinePoint { label: string; value: number | null; display: string }

const props = defineProps<{ points: LinePoint[]; title: string; description: string; valueLabel: string }>()
const id = useId()

const width = 640
const height = 200
const left = 44
const right = 8
const top = 10
const bottom = 24
const plotW = width - left - right
const plotH = height - top - bottom

const max = computed(() => Math.max(0, ...props.points.map((p) => p.value ?? 0)))
/** Obere Grenze der Achse: eine runde Zahl über dem größten Wert. */
const ceiling = computed(() => {
  const m = max.value
  if (m <= 0) return 1
  const magnitude = 10 ** Math.floor(Math.log10(m))
  const step = [1, 2, 2.5, 5, 10].find((s) => s * magnitude >= m) ?? 10

  return step * magnitude
})
const x = (i: number): number => left + (props.points.length > 1 ? (plotW * i) / (props.points.length - 1) : plotW / 2)
const y = (v: number): number => top + plotH * (1 - v / ceiling.value)
/** Zusammenhängende Abschnitte mit Werten. */
const parts = computed(() => {
  const result: { x: number; y: number }[][] = []
  props.points.forEach((point, i) => {
    if (point.value === null) return
    if (i === 0 || props.points[i - 1]!.value === null) result.push([])
    result[result.length - 1]!.push({ x: x(i), y: y(point.value) })
  })

  return result
})
const coordinates = (part: { x: number; y: number }[]): string => part.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ')
const lines = computed(() => parts.value.filter((part) => part.length > 1).map((part) => {
  const line = coordinates(part)

  return { line, area: `${part[0]!.x.toFixed(1)},${top + plotH} ${line} ${part[part.length - 1]!.x.toFixed(1)},${top + plotH}` }
}))
const dots = computed(() => parts.value.filter((part) => part.length === 1).map((part) => part[0]!))
const ticks = computed(() => [0, 0.5, 1].map((f) => ({ y: y(ceiling.value * f), label: new Intl.NumberFormat('de-DE', { maximumFractionDigits: ceiling.value < 5 ? 1 : 0 }).format(ceiling.value * f) })))
/** Höchstens sieben Beschriftungen auf der Zeitachse. */
const labels = computed(() => {
  const every = Math.max(1, Math.ceil(props.points.length / 7))

  return props.points.map((p, i) => ({ i, label: p.label })).filter(({ i }) => i % every === 0)
})
const summary = computed(() => {
  const known = props.points.filter((p) => p.value !== null)
  if (known.length === 0) return `${props.description} Keine Werte.`
  const top = known.reduce((a, b) => (b.value! > a.value! ? b : a))

  return `${props.description} Höchster Wert ${top.display} am ${top.label}.`
})
</script>

<template>
  <figure class="rp-chart">
    <svg class="bc-chart" :viewBox="`0 0 ${width} ${height}`" role="img" :aria-labelledby="`${id}-t ${id}-d`">
      <title :id="`${id}-t`">{{ title }}</title>
      <desc :id="`${id}-d`">{{ summary }}</desc>
      <g v-for="tick in ticks" :key="tick.label">
        <line class="bc-chart__grid" :x1="left" :x2="width - right" :y1="tick.y" :y2="tick.y" />
        <text class="bc-chart__label" :x="left - 6" :y="tick.y + 4" text-anchor="end">{{ tick.label }}</text>
      </g>
      <g v-for="(part, i) in lines" :key="`l${i}`">
        <polygon class="bc-chart__area" :points="part.area" />
        <polyline class="bc-chart__line" :points="part.line" />
      </g>
      <circle v-for="(dot, i) in dots" :key="`d${i}`" class="bc-chart__dot" :cx="dot.x" :cy="dot.y" r="4" />
      <text v-for="l in labels" :key="l.i" class="bc-chart__label" :x="x(l.i)" :y="height - 6" text-anchor="middle">{{ l.label }}</text>
    </svg>
    <details class="rp-chart-data">
      <summary>Werte als Tabelle</summary>
      <div class="bc-table-wrap">
        <table class="bc-table">
          <thead><tr><th>Zeit</th><th class="bc-num">{{ valueLabel }}</th></tr></thead>
          <tbody><tr v-for="p in points" :key="p.label"><td>{{ p.label }}</td><td class="bc-num">{{ p.display }}</td></tr></tbody>
        </table>
      </div>
    </details>
  </figure>
</template>
