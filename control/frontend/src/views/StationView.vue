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
import PlayersTab from './station/PlayersTab.vue'
import MigrationTab from './station/MigrationTab.vue'
import TeamTab from './station/TeamTab.vue'
import GeneralTab from './station/GeneralTab.vue'
import AlertChannels from './station/AlertChannels.vue'
import SoundTab from './station/SoundTab.vue'
import StatsTab from './station/StatsTab.vue'
import VideoTab from './station/VideoTab.vue'
import ProgrammeTab from './station/ProgrammeTab.vue'
import ReportsTab from './station/ReportsTab.vue'
import UsageReportTab from './station/UsageReportTab.vue'
import RecordingTab from './station/RecordingTab.vue'
import SetupChecklist from './station/SetupChecklist.vue'

interface StationTab { key: string; label: string; group: 'live' | 'setup'; parts: Component[] }

const route = useRoute()
const station = ref<StationDetail | null>(null)
const error = ref<string | null>(null)
const tabList = ref<HTMLElement | null>(null)
const slug = computed(() => String(route.params.slug))
const manage = computed(() => canManage(slug.value))

/**
 * Zwei Gruppen: „Im Betrieb“ für das, was läuft und wie gehört wird, „Einrichtung“ in der Reihenfolge, in der ein neuer
 * Sender eingerichtet wird: Zuspielung, Hörer-Streams, Klang, Adressen, Player, Team, Allgemein. Die Schlüssel bleiben die
 * Adressen der Reiter.
 */
const tabs = computed<StationTab[]>(() => [
  { key: '', label: 'Live', group: 'live', parts: [LiveTab] },
  { key: 'stats', label: 'Statistik', group: 'live', parts: [StatsTab] },
  { key: 'programme', label: 'Sendeplan', group: 'live', parts: [ProgrammeTab] },
  { key: 'reports', label: 'Mediadaten', group: 'live', parts: [ReportsTab] },
  { key: 'usage-report', label: 'Sendemeldung', group: 'live', parts: [UsageReportTab] },
  ...(manage.value ? [{ key: 'recording', label: 'Mitschnitt', group: 'live' as const, parts: [RecordingTab] }] : []),
  { key: 'source', label: 'Zuspielung', group: 'setup', parts: [SourceTab] },
  { key: 'streams', label: 'Hörer-Streams', group: 'setup', parts: manage.value ? [StreamsTab, RelaysTab] : [StreamsTab] },
  { key: 'sound', label: 'Klang', group: 'setup', parts: [SoundTab] },
  { key: 'addresses', label: 'Adressen', group: 'setup', parts: [HostsTab, MigrationTab] },
  { key: 'players', label: 'Player', group: 'setup', parts: [PlayersTab] },
  { key: 'video', label: 'Video', group: 'setup', parts: [VideoTab] },
  ...(manage.value ? [{ key: 'team', label: 'Team', group: 'setup' as const, parts: [TeamTab] }] : []),
  { key: 'general', label: 'Allgemein', group: 'setup', parts: manage.value ? [GeneralTab, AlertChannels] : [GeneralTab] },
])
const GROUP_LABELS: Record<StationTab['group'], string> = { live: 'Im Betrieb', setup: 'Einrichtung' }
/** Reiter je Gruppe: Passen nicht alle in eine Zeile, bekommt jede Gruppe ihre eigene. */
const tabGroups = computed(() => (['live', 'setup'] as const).map((key) => ({ key, label: GROUP_LABELS[key], tabs: tabs.value.filter((tab) => tab.group === key) })))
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
    <SetupChecklist v-if="manage" :key="station.slug" :station="station" />
    <section class="bc-panel" aria-labelledby="station-tab-title">
      <nav aria-label="Bereiche des Senders">
        <ul ref="tabList" class="bc-tabs rp-station-tabs" data-testid="station-tabs">
          <li v-for="group in tabGroups" :key="group.key" class="rp-tab-section">
            <span class="rp-tab-group" aria-hidden="true">{{ group.label }}</span>
            <ul>
              <li v-for="tab in group.tabs" :key="tab.key">
                <RouterLink :to="tabPath(tab)" :aria-current="current.key === tab.key ? 'page' : undefined" :aria-label="`${group.label}: ${tab.label}`">{{ tab.label }}</RouterLink>
              </li>
            </ul>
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
