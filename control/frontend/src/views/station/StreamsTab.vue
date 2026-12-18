<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import SwitchField from '@/components/SwitchField.vue'
import ApplySelect from '@/components/ApplySelect.vue'
import { api, errorMessage } from '@/api'
import { codecLabel } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { restartLines, stationListeners } from '@/lib/impact'
import { session } from '@/session'
import type { StationDetail, StationStream } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const streams = ref<StationStream[] | null>(null)
const error = ref<string | null>(null)
const pending = ref<string | null>(null)
const deliveryOptions: { value: StationStream['delivery_mode']; label: string }[] = [
  { value: 'redirect', label: 'Zum nächsten freien Server weiterleiten (empfohlen)' },
  { value: 'proxy', label: 'Immer über die Adresse der Plattform' },
]

async function load(): Promise<void> {
  try {
    streams.value = (await api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`)).streams
  } catch (e) {
    error.value = errorMessage(e)
  }
}

/** Satz zu den Hörern genau dieses Streams, die beim Abschalten getrennt bleiben. */
function streamListenersLine(count: number | undefined): string | null {
  if (count === undefined) return null
  if (count === 0) return 'Diesen Stream hört gerade niemand.'

  return count === 1 ? '1 Hörer hört gerade genau diesen Stream und bleibt getrennt.' : `${count} Hörer hören gerade genau diesen Stream und bleiben getrennt.`
}

async function toggle(stream: StationStream, enabled: boolean): Promise<void> {
  const listeners = await stationListeners(props.station.slug)
  const perStream = enabled ? null : streamListenersLine(listeners.streams[stream.template])
  const ok = await confirmAction({
    title: enabled ? `${stream.name} einschalten?` : `${stream.name} abschalten?`,
    lines: [
      ...(enabled ? [`Der Stream ist danach unter seinen Adressen erreichbar.`] : [`Die Adressen von ${stream.name} liefern danach keinen Ton mehr.`]),
      ...(perStream ? [perStream] : []),
      ...restartLines(props.station.name, listeners.total),
    ],
    confirmLabel: enabled ? 'Stream einschalten' : 'Stream abschalten',
    tone: enabled ? 'default' : 'danger',
  })
  if (ok) await update(stream, { enabled })
}

async function update(stream: StationStream, change: Partial<Pick<StationStream, 'enabled' | 'delivery_mode'>>): Promise<void> {
  error.value = null
  pending.value = stream.template
  try {
    await api('PATCH', `/api/stations/${props.station.slug}/streams/${stream.template}`, change)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
    await load()
  }
  pending.value = null
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body rp-streams">
    <ErrorAlert :message="error" />
    <p style="margin: 0">
      Aus der Zuspielung macht die Plattform diese Streams. Gib jedem Ort, an dem gehört wird, seine eigene Adresse: So zeigt
      die Statistik später, woher die Hörer kommen.
    </p>
    <p class="rp-hint" style="margin: 0">
      Ein weiteres Format, etwa AAC mit 64 kbps, kommt als Stream-Format für alle Sender dazu.
      <RouterLink v-if="session.user?.is_operator" to="/templates">Stream-Formate verwalten</RouterLink>
      <template v-else>Das richtet der Betreiber der Plattform ein.</template>
    </p>
    <p v-if="!streams && !error" class="rp-loading">Lade die Hörer-Streams …</p>
    <p v-else-if="streams && streams.length === 0" class="rp-empty">
      Dieser Sender hat noch keinen Hörer-Stream. Lege unter „Stream-Formate“ ein Format an und schalte „Bei bestehenden Sendern ergänzen“ ein.
    </p>
    <article v-for="stream in streams ?? []" :key="stream.template" class="rp-stream" :class="{ 'rp-stream--off': !stream.enabled }" :data-testid="`stream-${stream.template}`">
      <header class="rp-stream__head">
        <div>
          <h3 class="rp-stream__title">{{ codecLabel(stream.codec, stream.aac_profile) }} · {{ stream.bitrate }} kbps</h3>
          <p class="rp-stream__sub">
            <span class="rp-mono">{{ stream.mount }}</span>
            <span v-if="stream.passthrough"> · wird unverändert aus der Zuspielung weitergegeben</span>
          </p>
        </div>
        <div v-if="manage" class="rp-stream__state">
          <span aria-hidden="true">{{ stream.enabled ? 'Läuft' : 'Abgeschaltet' }}</span>
          <SwitchField :model-value="stream.enabled" :label="`${stream.name} läuft`" :disabled="pending === stream.template" @update:model-value="(value: boolean) => toggle(stream, value)" />
        </div>
        <StatusIcon v-else :state="stream.enabled ? 'ok' : 'off'" :label="stream.enabled ? 'Läuft' : 'Abgeschaltet'" show-label />
      </header>
      <dl class="rp-facts rp-stream__urls">
        <template v-for="url in stream.urls" :key="url.channel">
          <dt>{{ url.label }}</dt><dd><CopyField :value="url.url" :label="`Adresse für ${url.label}`" /></dd>
        </template>
        <dt>Playlist M3U</dt><dd><CopyField :value="stream.playlists.m3u" label="M3U-Playlist" /></dd>
        <dt>Playlist PLS</dt><dd><CopyField :value="stream.playlists.pls" label="PLS-Playlist" /></dd>
      </dl>
      <details v-if="manage" class="rp-guide">
        <summary>Erweitert</summary>
        <div class="rp-stack" style="padding-top: 12px">
          <ApplySelect
            :model-value="stream.delivery_mode"
            :options="deliveryOptions"
            :label="`Wie Hörer von ${stream.name} verbunden werden`"
            :busy="pending === stream.template"
            @apply="(value: StationStream['delivery_mode']) => update(stream, { delivery_mode: value })"
          />
          <p class="rp-hint" style="margin: 0">
            Mit Weiterleitung schickt die Plattform jeden Hörer zu einem Server mit freier Kapazität. „Immer über die Adresse der
            Plattform“ brauchen alte Empfänger, die keiner Weiterleitung folgen.
          </p>
        </div>
      </details>
    </article>
  </div>
</template>
