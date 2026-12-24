<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import HostText from '@/components/HostText.vue'
import { computed, onMounted, ref } from 'vue'
import { RefreshCw, Trash2 } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import CopyField from '@/components/CopyField.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { confirmAction } from '@/lib/confirm'
import { aliasAddress, dnsLabel, dnsState, leaving, nextHostMessage, statusFormatLabels, tlsMethodLabels } from '@/lib/hosts'
import type { CustomHost, HostAlias, HostsResponse, StationDetail, StationStream, TlsMethod } from '@/types'

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const data = ref<HostsResponse | null>(null)
const streams = ref<StationStream[]>([])
const loadError = ref<string | null>(null)
const message = ref<string | null>(null)
const hostForm = ref<{ host: string; tls_method: TlsMethod }>({ host: '', tls_method: 'http' })
const emptyAlias = () => ({ host: '', port: '' as number | '', path: '', target_kind: 'stream' as 'stream' | 'status', stream: streams.value[0]?.template ?? '', status_format: 'shoutcast-7' })
const aliasForm = ref(emptyAlias())
const hostAction = useForm()
const aliasAction = useForm()
const messageTone = ref<'ok' | 'warn'>('ok')
const canAddAlias = computed(() => !!data.value && (data.value.hosts.length > 0 || data.value.legacy_ports.length > 0))

async function load(): Promise<void> {
  loadError.value = null
  try {
    const [h, s] = await Promise.all([
      api<HostsResponse>('GET', `/api/stations/${props.station.slug}/hosts`),
      api<{ streams: StationStream[] }>('GET', `/api/stations/${props.station.slug}/streams`),
    ])
    data.value = h
    streams.value = s.streams
    if (aliasForm.value.stream === '' && s.streams[0]) aliasForm.value.stream = s.streams[0].template
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

function streamName(slug: string | null): string {
  return streams.value.find((s) => s.template === slug)?.name ?? slug ?? ''
}

function target(alias: HostAlias): string {
  return alias.target_kind === 'stream' ? `Stream ${streamName(alias.stream)}` : statusFormatLabels[alias.status_format ?? 'shoutcast-7']
}

async function addHost(): Promise<void> {
  message.value = null
  const result = await hostAction.run(() => api<CustomHost>('POST', `/api/stations/${props.station.slug}/hosts`, hostForm.value))
  if (!result) return
  messageTone.value = result.ready ? 'ok' : 'warn'
  message.value = result.ready
    ? `${result.host} ist eingetragen und zeigt auf die Plattform. Das Zertifikat kommt automatisch.`
    : `${result.host} ist eingetragen und wartet auf DNS. ${nextHostMessage(result)} Die Plattform prüft regelmäßig neu; sofort geht es mit dem Knopf zum Neuprüfen neben der Domain.`
  hostForm.value = { host: '', tls_method: 'http' }
  await load()
}

async function check(host: CustomHost): Promise<void> {
  message.value = null
  const result = await hostAction.run(() => api<CustomHost>('POST', `/api/stations/${props.station.slug}/hosts/${host.id}/check`))
  if (result) Object.assign(host, result)
}

async function changeTls(host: CustomHost, method: TlsMethod): Promise<void> {
  message.value = null
  const result = await hostAction.run(() => api<CustomHost>('PATCH', `/api/stations/${props.station.slug}/hosts/${host.id}`, { tls_method: method }))
  if (result) Object.assign(host, result)
}

async function removeHost(host: CustomHost): Promise<void> {
  const players = host.players ?? []
  const ok = await confirmAction({
    title: `${host.host} entfernen?`,
    lines: [
      'Hörer, die den Sender über diese Domain aufrufen, erreichen ihn danach nicht mehr. Apps und Verzeichnisse mit dieser Adresse brauchen dann eine andere.',
      ...(players.length ? ['Diese Player laufen über die Domain. Kopiere danach im Baukasten den neuen Code und tausche ihn auf deinen Websites aus:'] : []),
    ],
    items: players,
    confirmLabel: 'Domain entfernen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await hostAction.run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/hosts/${host.id}${players.length ? '?confirm_players=1' : ''}`))
  if (!result) return
  messageTone.value = 'ok'
  message.value = result.message
  await load()
}

async function addAlias(): Promise<void> {
  message.value = null
  const f = aliasForm.value
  const body = {
    host: f.host || null,
    port: f.port === '' ? null : f.port,
    path: f.path,
    target_kind: f.target_kind,
    stream: f.target_kind === 'stream' ? f.stream : null,
    status_format: f.target_kind === 'status' ? f.status_format : null,
  }
  const result = await aliasAction.run(() => api<HostAlias>('POST', `/api/stations/${props.station.slug}/aliases`, body))
  if (!result) return
  message.value = `Die bisherige Adresse ${aliasAddress(result)} führt jetzt zu: ${target(result)}.`
  aliasForm.value = emptyAlias()
  await load()
}

async function removeAlias(alias: HostAlias): Promise<void> {
  const ok = await confirmAction({
    title: 'Bisherige Adresse entfernen?',
    lines: [`Player und Verzeichnisse, die noch ${aliasAddress(alias)} nutzen, bekommen danach keinen Stream mehr.`],
    confirmLabel: 'Adresse entfernen',
    tone: 'danger',
  })
  if (!ok) return
  const result = await aliasAction.run(() => api<{ message: string }>('DELETE', `/api/stations/${props.station.slug}/aliases/${alias.id}`))
  if (!result) return
  messageTone.value = 'ok'
  message.value = result.message
  await load()
}

/** Die nötigen Einträge stehen da, bis die Domain läuft, und wieder, sobald ein Eintrag fehlt. */
function showRecords(host: CustomHost): boolean {
  return (!host.ready || leaving(host)) && host.records.length > 0
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body rp-stack">
    <ErrorAlert :message="loadError" />
    <div v-if="message" :class="['bc-alert', `bc-alert--${messageTone}`]" role="status" data-testid="hosts-message"><p>{{ message }}</p></div>

    <p v-if="!data && !loadError" class="rp-loading" role="status">Lade die Adressen des Senders …</p>
    <template v-if="data">
      <section class="rp-stack" aria-labelledby="hosts-title">
        <h3 id="hosts-title" class="rp-section-title">Eigene Domains</h3>
        <p class="rp-hint">
          Unter einer eigenen Domain wie listen.sender.de erreichen Hörer den Sender mit HTTP und HTTPS. Lege dafür beim Anbieter der Domain einen
          CNAME auf <code class="rp-mono">{{ data.platform_host }}</code> an. Sobald die Prüfung bestanden ist, holt die Plattform das Zertifikat.
          <template v-if="data.tls_methods.length > 1">Das Zertifikat kommt über HTTP oder, wenn Port 80 nicht erreichbar ist, über einen zweiten CNAME für _acme-challenge (DNS-Alias).</template>
        </p>
        <ErrorAlert title="Domain nicht gespeichert" :message="hostAction.error.value" />
        <table v-if="data.hosts.length" class="bc-table">
          <thead>
            <tr><th class="rp-col-wide">Domain</th><th class="bc-hide-narrow">DNS-Prüfung</th><th><span class="bc-sr">Aktionen</span></th></tr>
          </thead>
          <tbody>
            <template v-for="host in data.hosts" :key="host.id">
              <tr :class="{ 'rp-row--open': showRecords(host) }">
                <td>
                  <span class="bc-row-title"><StatusIcon :state="dnsState(host)" :label="dnsLabel(host)" /> <HostText :text="host.host" /></span>
                  <span class="bc-row-sub bc-only-narrow">{{ host.dns_message ?? dnsLabel(host) }}<template v-if="host.tls_message"> · {{ host.tls_message }}</template></span>
                  <div v-if="manage && data.tls_methods.length > 1" class="rp-tls-choice">
                    <label :for="`tls-${host.id}`">Zertifikat</label>
                    <select :id="`tls-${host.id}`" class="bc-input" :value="host.tls_method" :disabled="hostAction.busy.value" @change="changeTls(host, ($event.target as HTMLSelectElement).value as TlsMethod)">
                      <option v-for="method in data.tls_methods" :key="method" :value="method">{{ tlsMethodLabels[method] }}</option>
                    </select>
                  </div>
                </td>
                <td class="bc-hide-narrow">{{ host.dns_message ?? dnsLabel(host) }}<template v-if="host.tls_message"><br>{{ host.tls_message }}</template></td>
                <td class="rp-row-actions">
                  <template v-if="manage">
                    <button class="bc-button bc-button--icon" type="button" :title="`DNS von ${host.host} neu prüfen`" :disabled="hostAction.busy.value" @click="check(host)">
                      <RefreshCw aria-hidden="true" /><span class="bc-sr">DNS von {{ host.host }} neu prüfen</span>
                    </button>
                    <button class="bc-button bc-button--icon" type="button" :title="`${host.host} entfernen`" :disabled="hostAction.busy.value" @click="removeHost(host)">
                      <Trash2 aria-hidden="true" /><span class="bc-sr">{{ host.host }} entfernen</span>
                    </button>
                  </template>
                </td>
              </tr>
              <tr v-if="showRecords(host)">
                <td colspan="3" class="rp-records" :data-testid="`records-${host.id}`">
                  <p class="rp-hint">Diese Einträge beim Anbieter der Domain anlegen:</p>
                  <dl class="rp-records__list">
                    <template v-for="record in host.records" :key="record.name">
                      <dt><span class="rp-label">{{ record.type }}</span> <span class="rp-mono">{{ record.name }}</span></dt>
                      <dd><CopyField :value="record.value" :label="`${record.type}-Wert für ${record.name}`" /></dd>
                    </template>
                  </dl>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
        <p v-else class="rp-hint">Noch keine eigene Domain eingetragen.</p>
        <form v-if="manage" class="rp-inline-form" @submit.prevent="addHost">
          <div>
            <label for="host-name">Neue Domain</label>
            <input id="host-name" v-model="hostForm.host" class="bc-input rp-mono" required placeholder="listen.sender.de" :aria-invalid="!!hostAction.fields.value.host" :aria-describedby="describedBy(hostAction.fields.value.host, 'host-name')" />
            <FieldError for-id="host-name" :message="hostAction.fields.value.host" />
          </div>
          <div v-if="data.tls_methods.length > 1">
            <label for="host-tls">Zertifikat</label>
            <select id="host-tls" v-model="hostForm.tls_method" class="bc-input">
              <option v-for="method in data.tls_methods" :key="method" :value="method">{{ tlsMethodLabels[method] }}</option>
            </select>
          </div>
          <button class="bc-button" type="submit" :disabled="hostAction.busy.value">Domain eintragen</button>
        </form>
      </section>

      <section class="rp-stack" aria-labelledby="aliases-title">
        <h3 id="aliases-title" class="rp-section-title">Bisherige Stream-Adressen</h3>
        <p class="rp-hint">
          Das sind die Stream-Adressen vom bisherigen Server, die noch in Apps, Verzeichnissen und Playern stehen. Die Plattform beantwortet sie
          weiter. Ein alter Port wie 8040 muss dafür auf dem Server freigegeben sein.
          <template v-if="data.legacy_ports.length">Freigegeben: <span class="rp-mono">{{ data.legacy_ports.join(', ') }}</span>.</template>
          <template v-else>Zurzeit ist kein alter Port freigegeben; das richtet der Betrieb der Plattform ein (LEGACY_LISTENER_PORTS).</template>
        </p>
        <ErrorAlert title="Bisherige Adresse nicht gespeichert" :message="aliasAction.error.value" />
        <table v-if="data.aliases.length" class="bc-table">
          <thead>
            <tr><th class="rp-col-wide">Adresse</th><th class="bc-hide-narrow">Führt zu</th><th><span class="bc-sr">Aktionen</span></th></tr>
          </thead>
          <tbody>
            <tr v-for="alias in data.aliases" :key="alias.id">
              <td>
                <span class="bc-row-title"><HostText :text="aliasAddress(alias)" /></span>
                <span class="bc-row-sub bc-only-narrow">{{ target(alias) }}</span>
              </td>
              <td class="bc-hide-narrow">{{ target(alias) }}</td>
              <td class="rp-row-actions">
                <button v-if="manage" class="bc-button bc-button--icon" type="button" :title="`${aliasAddress(alias)} entfernen`" :disabled="aliasAction.busy.value" @click="removeAlias(alias)">
                  <Trash2 aria-hidden="true" /><span class="bc-sr">{{ aliasAddress(alias) }} entfernen</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-else class="rp-hint">Noch keine bisherige Adresse eingetragen.</p>

        <form v-if="manage && canAddAlias" class="rp-stack" @submit.prevent="addAlias">
          <h4 class="rp-subtitle">Bisherige Adresse hinzufügen</h4>
          <div class="rp-grid-2">
            <div>
              <label for="alias-host">Domain</label>
              <select id="alias-host" v-model="aliasForm.host" class="bc-select" :aria-invalid="!!aliasAction.fields.value.host" :aria-describedby="describedBy(aliasAction.fields.value.host, 'alias-host')">
                <option value="">Jede Domain (nur mit Port)</option>
                <option v-for="h in data.hosts" :key="h.id" :value="h.host">{{ h.host }}</option>
              </select>
            </div>
            <div>
              <label for="alias-port">Alter Port</label>
              <select id="alias-port" v-model="aliasForm.port" class="bc-select" :aria-invalid="!!aliasAction.fields.value.port" :aria-describedby="describedBy(aliasAction.fields.value.port, 'alias-port')">
                <option value="">Standard (80 und 443)</option>
                <option v-for="p in data.legacy_ports" :key="p" :value="p">{{ p }}</option>
              </select>
            </div>
            <div>
              <label for="alias-path">Pfad</label>
              <input id="alias-path" v-model="aliasForm.path" class="bc-input rp-mono" required placeholder="/sender.mp3" :aria-invalid="!!aliasAction.fields.value.path" :aria-describedby="describedBy(aliasAction.fields.value.path, 'alias-path', 'alias-path-hint')" />
              <FieldError for-id="alias-path" :message="aliasAction.fields.value.path" />
              <p id="alias-path-hint" class="rp-hint">Für alte Shoutcast-Adressen wie <span class="rp-mono">:8040/;</span> trägst du <span class="rp-mono">/</span> ein.</p>
            </div>
            <div>
              <label for="alias-kind">Führt zu</label>
              <select id="alias-kind" v-model="aliasForm.target_kind" class="bc-select">
                <option value="stream">einem Stream</option>
                <option value="status">einer Statusseite</option>
              </select>
            </div>
            <div v-if="aliasForm.target_kind === 'stream'">
              <label for="alias-stream">Stream</label>
              <select id="alias-stream" v-model="aliasForm.stream" class="bc-select" :aria-invalid="!!aliasAction.fields.value.stream" :aria-describedby="describedBy(aliasAction.fields.value.stream, 'alias-stream')">
                <option v-for="s in streams" :key="s.template" :value="s.template">{{ s.name }}</option>
              </select>
            </div>
            <div v-else>
              <label for="alias-status">Statusseite</label>
              <select id="alias-status" v-model="aliasForm.status_format" class="bc-select">
                <option v-for="f in data.status_formats" :key="f" :value="f">{{ statusFormatLabels[f] }}</option>
              </select>
            </div>
          </div>
          <div class="rp-actions"><button class="bc-button" type="submit" :disabled="aliasAction.busy.value">Adresse hinzufügen</button></div>
        </form>
        <p v-else-if="manage" class="rp-hint">Trag zuerst eine eigene Domain ein, oder lass einen alten Port freigeben.</p>
      </section>
    </template>
  </div>
</template>
