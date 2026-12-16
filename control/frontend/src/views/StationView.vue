<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { canManage } from '@/session'
import { pageCrumbs } from '@/lib/crumbs'
import type { StationDetail } from '@/types'
import OverviewTab from './station/OverviewTab.vue'
import SourceTab from './station/SourceTab.vue'
import StreamsTab from './station/StreamsTab.vue'
import TeamTab from './station/TeamTab.vue'
import RelaysTab from './station/RelaysTab.vue'
import LiveTab from './station/LiveTab.vue'
import HostsTab from './station/HostsTab.vue'
import MigrationTab from './station/MigrationTab.vue'

const route = useRoute()
const station = ref<StationDetail | null>(null)
const error = ref<string | null>(null)
const slug = computed(() => String(route.params.slug))
const manage = computed(() => canManage(slug.value))

const tabs = computed(() => [
  { key: '', label: 'Übersicht', component: OverviewTab },
  { key: 'live', label: 'Live', component: LiveTab },
  { key: 'source', label: 'Quelle', component: SourceTab },
  { key: 'streams', label: 'Streams', component: StreamsTab },
  { key: 'domains', label: 'Domains', component: HostsTab },
  { key: 'migration', label: 'Umzug', component: MigrationTab },
  ...(manage.value ? [{ key: 'relays', label: 'Weitergabe', component: RelaysTab }, { key: 'team', label: 'Team', component: TeamTab }] : []),
])
const current = computed(() => tabs.value.find((t) => t.key === String(route.params.tab ?? '')) ?? tabs.value[0]!)

async function load(): Promise<void> {
  error.value = null
  try {
    station.value = await api<StationDetail>('GET', `/api/stations/${slug.value}`)
    pageCrumbs.value = [{ label: 'Sender', to: '/stations' }, { label: station.value.name }]
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(slug, load, { immediate: true })
</script>

<template>
  <ErrorAlert :message="error" />
  <template v-if="station">
    <PageTitle :title="station.name">
      <p class="rp-actions">
        <StatusIcon :state="station.enabled ? 'ok' : 'off'" :label="station.enabled ? 'Sender eingeschaltet' : 'Sender ausgeschaltet'" show-label />
        <span class="rp-muted rp-mono">{{ station.slug }}</span>
      </p>
    </PageTitle>
    <section class="bc-panel">
      <ul class="bc-tabs">
        <li v-for="tab in tabs" :key="tab.key">
          <RouterLink :to="`/stations/${station.slug}${tab.key ? '/' + tab.key : ''}`" :aria-current="current.key === tab.key ? 'page' : undefined">{{ tab.label }}</RouterLink>
        </li>
      </ul>
      <component :is="current.component" :station="station" :manage="manage" @changed="load" />
    </section>
  </template>
</template>
