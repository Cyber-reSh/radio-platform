<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { Link2 } from '@lucide/vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { codecLabel } from '@/format'
import type { StationDetail, StationStream } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const streams = ref<StationStream[] | null>(null)
const error = ref<string | null>(null)
const open = ref<string | null>(null)

async function load(): Promise<void> {
  try {
    streams.value = (await api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`)).streams
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function update(stream: StationStream, change: Partial<Pick<StationStream, 'enabled' | 'delivery_mode'>>): Promise<void> {
  error.value = null
  try {
    await api('PATCH', `/api/stations/${props.station.slug}/streams/${stream.template}`, change)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
    await load()
  }
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body" style="padding-bottom: 0">
    <ErrorAlert :message="error" />
    <p style="margin-top: 0">Alle Streams entstehen aus einer Quelle. Die Adressen enthalten den Verbreitungsweg (<code class="rp-mono">?src=</code>), damit die Statistik später zeigt, woher die Hörer kommen.</p>
  </div>
  <p v-if="!streams && !error" class="rp-loading bc-panel__body">Lade Streams …</p>
  <div v-else-if="streams" class="bc-table-wrap">
    <table class="bc-table">
      <thead><tr><th>Stream</th><th class="bc-hide-narrow">Format</th><th class="bc-hide-narrow">Auslieferung</th><th>Aktiv</th><th><span class="bc-sr">Adressen</span></th></tr></thead>
      <tbody>
        <template v-for="stream in streams" :key="stream.template">
          <tr>
            <td>
              <span class="bc-row-title">{{ stream.name }}</span>
              <span class="bc-row-sub"><span class="rp-mono">{{ stream.mount }}</span><span class="bc-only-narrow"> · {{ codecLabel(stream.codec, stream.aac_profile) }} {{ stream.bitrate }} kbps{{ stream.passthrough ? ' · unverändert durchgereicht' : '' }}</span></span>
            </td>
            <td class="bc-hide-narrow">
              {{ codecLabel(stream.codec, stream.aac_profile) }} · {{ stream.bitrate }} kbps
              <span v-if="stream.passthrough" class="rp-muted"> · unverändert durchgereicht</span>
            </td>
            <td class="bc-hide-narrow">
              <select v-if="manage" class="bc-select" :value="stream.delivery_mode" :aria-label="`Auslieferung von ${stream.name}`" @change="update(stream, { delivery_mode: ($event.target as HTMLSelectElement).value as StationStream['delivery_mode'] })">
                <option value="redirect">Weiterleitung zum nächsten Server</option>
                <option value="proxy">Direkt über die Plattform-Adresse</option>
              </select>
              <span v-else>{{ stream.delivery_mode === 'redirect' ? 'Weiterleitung' : 'Direkt' }}</span>
            </td>
            <td>
              <SwitchField v-if="manage" :model-value="stream.enabled" :label="`${stream.name} aktiv`" @update:model-value="(value: boolean) => update(stream, { enabled: value })" />
              <StatusIcon v-else :state="stream.enabled ? 'ok' : 'off'" :label="stream.enabled ? 'aktiv' : 'aus'" />
            </td>
            <td class="bc-num">
              <button class="bc-button bc-button--icon" type="button" :title="`Adressen von ${stream.name}`" :aria-expanded="open === stream.template" @click="open = open === stream.template ? null : stream.template">
                <Link2 aria-hidden="true" /><span class="bc-sr">Adressen von {{ stream.name }}</span>
              </button>
            </td>
          </tr>
          <tr v-if="open === stream.template">
            <td colspan="5">
              <dl class="rp-facts">
                <template v-for="url in stream.urls" :key="url.channel">
                  <dt>{{ url.label }}</dt><dd><CopyField :value="url.url" :label="`Adresse für ${url.label}`" /></dd>
                </template>
                <dt>Playlist M3U</dt><dd><CopyField :value="stream.playlists.m3u" label="M3U-Playlist" /></dd>
                <dt>Playlist PLS</dt><dd><CopyField :value="stream.playlists.pls" label="PLS-Playlist" /></dd>
              </dl>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>
