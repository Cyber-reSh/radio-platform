<script setup lang="ts">
import type { MediaReportData } from '@/lib/reports'

/**
 * Mediadaten als Blatt Papier, in hellem und dunklem Modus gleich: So sieht der Bericht aus wie im PDF.
 * Die Diagramme kommen als SVG vom Server, der alle Texte darin maskiert.
 */
defineProps<{ report: MediaReportData; logoUrl?: string | null }>()
</script>

<template>
  <article class="rp-report" :style="{ '--rp-brand': report.brand.color, '--rp-brand-text': report.brand.text }" data-testid="report">
    <header class="rp-report__band">
      <div>
        <p class="rp-report__eyebrow">Mediadaten · Fassung {{ report.version }}</p>
        <h2 class="rp-report__title">{{ report.station.name }}</h2>
        <p class="rp-report__meta">{{ report.period_label }} · abgeschlossen am {{ report.version_created_at }}</p>
      </div>
      <span v-if="logoUrl" class="rp-report__logo"><img :src="logoUrl" :alt="`Logo ${report.station.name}`" /></span>
    </header>
    <p v-if="!report.current" class="rp-report__notice" data-testid="report-superseded">
      Für diesen Monat gibt es eine neuere Fassung. Diese Fassung bleibt zum Nachlesen abrufbar.
    </p>
    <div class="rp-report__body">
      <h3>Kennzahlen</h3>
      <p class="rp-report__definition">{{ report.definition }}</p>
      <dl class="rp-report__figures">
        <div v-for="figure in report.figures" :key="figure.key" class="rp-report__figure">
          <dt>{{ figure.label }}</dt>
          <dd class="rp-report__value">{{ figure.value }}</dd>
          <dd class="rp-report__definition">{{ figure.definition }}</dd>
          <dd v-if="figure.previous_month || figure.previous_year" class="rp-report__compare">
            <span v-if="figure.previous_month">Vormonat {{ figure.previous_month }}</span>
            <span v-if="figure.previous_year">Vorjahr {{ figure.previous_year }}</span>
          </dd>
        </div>
      </dl>
      <section v-for="section in report.sections" :key="section.key" class="rp-report__section">
        <h3>{{ section.title }}</h3>
        <p class="rp-report__definition">{{ section.definition }}</p>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div v-if="section.chart" class="rp-report__chart" v-html="section.chart"></div>
        <p v-if="section.rows.length === 0">Für diesen Monat gibt es dazu keine Daten.</p>
        <div v-else-if="section.key !== 'day'" class="rp-report__table">
          <table>
            <thead><tr><th v-for="(column, i) in section.columns" :key="column" :class="{ num: i > 0 }">{{ column }}</th></tr></thead>
            <tbody>
              <tr v-for="(row, r) in section.rows" :key="r">
                <td v-for="(cell, i) in row" :key="i" :class="{ num: i > 0 }">{{ cell }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
      <section class="rp-report__section">
        <h3>Regelstand dieser Fassung</h3>
        <dl class="rp-report__rules">
          <template v-for="rule in report.rules" :key="rule.label"><dt>{{ rule.label }}</dt><dd>{{ rule.value }}</dd></template>
        </dl>
      </section>
      <p class="rp-report__attribution">{{ report.attribution }}</p>
    </div>
  </article>
</template>
