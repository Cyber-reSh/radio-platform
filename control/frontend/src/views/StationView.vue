<script setup lang="ts">
import { computed, nextTick, ref, watch, type Component } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { canManage, session } from '@/session'
import { pageCrumbs } from '@/lib/crumbs'
import type { StationDetail } from '@/types'
import LiveTab from './station/LiveTab.vue'
import SourceTab from './station/SourceTab.vue'
import StreamsTab from './station/StreamsTab.vue'
import RelaysTab from './station/RelaysTab.vue'
import HostsTab from './station/HostsTab.vue'
import MigrationTab from './station/MigrationTab.vue'
import TeamTab from './station/TeamTab.vue'
import GeneralTab from './station/GeneralTab.vue'
import SoundTab from './station/SoundTab.vue'
import StatsTab from './station/StatsTab.vue'
import ProgrammeTab from './station/ProgrammeTab.vue'
import ReportsTab from './station/ReportsTab.vue'

interface StationTab { key: string; label: string; parts: Component[] }

const route = useRoute()
const station = ref<StationDetail | null>(null)
const error = ref<string | null>(null)
const tabList = ref<HTMLElement | null>(null)
const slug = computed(() => String(route.params.slug))
const manage = computed(() => canManage(slug.value))

/** Reihenfolge nach Häufigkeit: Was läuft und wie gehört wird, dann die Einrichtung von Quelle über Klang und Streams und Adressen bis zum Team. */
const tabs = computed<StationTab[]>(() => [
  { key: '', label: 'Live', parts: [LiveTab] },
  { key: 'stats', label: 'Statistik', parts: [StatsTab] },
  { key: 'programme', label: 'Sendeplan', parts: [ProgrammeTab] },
  { key: 'reports', label: 'Mediadaten', parts: [ReportsTab] },
  { key: 'source', label: 'Quelle', parts: [SourceTab] },
  { key: 'sound', label: 'Klang', parts: [SoundTab] },
  { key: 'streams', label: 'Streams', parts: manage.value ? [StreamsTab, RelaysTab] : [StreamsTab] },
  { key: 'addresses', label: 'Adressen', parts: [HostsTab, MigrationTab] },
  ...(manage.value ? [{ key: 'team', label: 'Team', parts: [TeamTab] }] : []),
  { key: 'general', label: 'Allgemein', parts: [GeneralTab] },
])
const current = computed(() => tabs.value.find((t) => t.key === String(route.params.tab ?? '')) ?? tabs.value[0]!)

function tabPath(tab: StationTab): string {
  return `/stations/${slug.value}${tab.key ? `/${tab.key}` : ''}`
}

async function load(): Promise<void> {
  const requested = slug.value
  error.value = null
  try {
    const loaded = await api<StationDetail>('GET', `/api/stations/${requested}`)
    if (requested !== slug.value) return
    station.value = loaded
    pageCrumbs.value = [{ label: 'Sender', to: '/stations' }, { label: loaded.name }]
  } catch (e) {
    if (requested === slug.value) error.value = errorMessage(e)
  }
}

watch(slug, () => {
  station.value = null
  pageCrumbs.value = [{ label: 'Sender', to: '/stations' }]
  void load()
}, { immediate: true })

// Fenstertitel nennt Reiter und Sender, damit sich mehrere offene Sender unterscheiden lassen.
watch([current, station], () => {
  if (!station.value) return
  document.title = `${current.value.label} · ${station.value.name} – ${session.meta?.platform_name ?? 'Radio-Plattform'}`
})

// Auf schmalen Bildschirmen scrollt die Reiterleiste waagerecht; der aktive Reiter bleibt sichtbar.
watch([current, station], async () => {
  await nextTick()
  tabList.value?.querySelector<HTMLElement>('[aria-current="page"]')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
})
</script>

<template>
  <template v-if="!station">
    <template v-if="error">
      <PageTitle title="Sender nicht geladen" />
      <ErrorAlert :message="error" />
      <p><RouterLink class="bc-button bc-button--secondary" to="/stations">Zur Senderliste</RouterLink></p>
    </template>
    <p v-else class="rp-loading">Lade den Sender …</p>
  </template>
  <template v-else>
    <ErrorAlert title="Sender nicht neu geladen" :message="error" />
    <PageTitle :title="station.name">
      <p class="rp-actions">
        <StatusIcon :state="station.enabled ? 'ok' : 'off'" :label="station.enabled ? 'Sender eingeschaltet' : 'Sender ausgeschaltet'" show-label />
        <span class="rp-muted rp-mono">{{ station.slug }}</span>
      </p>
    </PageTitle>
    <section class="bc-panel" aria-labelledby="station-tab-title">
      <nav aria-label="Bereiche des Senders">
        <ul ref="tabList" class="bc-tabs rp-station-tabs" data-testid="station-tabs">
          <li v-for="tab in tabs" :key="tab.key">
            <RouterLink :to="tabPath(tab)" :aria-current="current.key === tab.key ? 'page' : undefined">{{ tab.label }}</RouterLink>
          </li>
        </ul>
      </nav>
      <h2 id="station-tab-title" class="bc-sr">{{ current.label }}</h2>
      <div v-for="(part, index) in current.parts" :key="`${station.slug}:${current.key}:${index}`" class="rp-tab-part">
        <component :is="part" :station="station" :manage="manage" @changed="load" />
      </div>
    </section>
  </template>
</template>
