<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Pencil, RefreshCw, Trash2 } from '@lucide/vue'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import { confirmAction } from '@/lib/confirm'
import { deleteImpact, drainSentence, formatCount, formatMbit, groupCounts, groupState, nodeState, nodeSummary, nodeUsage } from '@/lib/edges'
import { describedBy } from '@/lib/fieldError'
import { useFormFocus } from '@/lib/formFocus'
import { RETRY_SECONDS, startPolling } from '@/lib/polling'
import { useForm } from '@/lib/useForm'
import type { EdgeGroup, EdgeOverview, EdgeSync } from '@/types'

type Draft = Omit<EdgeGroup, 'status'>

const data = ref<EdgeOverview | null>(null)
const loadError = ref<string | null>(null)
const draft = ref<Draft | null>(null)
const editing = ref<string | null>(null)
const saved = ref<string | null>(null)
const draftForm = ref<HTMLElement | null>(null)
const createButton = ref<HTMLElement | null>(null)
useFormFocus(() => draft.value, draftForm, createButton)
const { busy, error, fields, run } = useForm()
const rowAction = useForm()
let stopPolling: (() => void) | undefined

const groups = computed(() => data.value?.groups ?? [])
const nodes = computed(() => data.value?.nodes ?? [])
const eas = computed(() => data.value?.eas ?? null)
const sync = computed(() => data.value?.sync ?? null)
const certificateTitle = computed(() => {
  switch (data.value?.certificate.state) {
    case 'expiring': return 'Das Zertifikat der Edge-Server läuft bald ab'
    case 'expired': return 'Das Zertifikat der Edge-Server ist abgelaufen'
    case 'unreadable': return 'Das Zertifikat der Edge-Server ist nicht lesbar'
    default: return 'Das Zertifikat der Edge-Server fehlt'
  }
})

function blank(): Draft {
  return { name: '', capacity_tx_mbit: 1000, capacity_rx_mbit: 1000, scale_up_percent: 70, scale_down_percent: 30, min_active: 1, max_nodes: 3, min_spare: 0, max_spare: 1, server_type: '', location: '' }
}

function edit(group: EdgeGroup | null): void {
  saved.value = null
  error.value = null
  fields.value = {}
  editing.value = group?.name ?? null
  if (group) {
    const { status: _status, ...values } = group
    draft.value = { ...values }
  } else {
    draft.value = blank()
  }
}

async function load(): Promise<number> {
  try {
    data.value = await api<EdgeOverview>('GET', '/api/edges')
    loadError.value = null
  } catch (e) {
    loadError.value = errorMessage(e)
  }

  return data.value?.refresh_seconds ?? RETRY_SECONDS
}

/** Übernimmt, was das Speichern über Consul gemeldet hat; die Erfolgsmeldung erscheint nur, wenn Consul den Stand hat. */
function applySync(result: EdgeSync, message: string): void {
  if (data.value) data.value.sync = result
  saved.value = result.state === 'failed' ? null : message
}

async function save(): Promise<void> {
  if (!draft.value) return
  const { name, ...values } = draft.value
  const result = await run(() =>
    editing.value
      ? api<{ sync: EdgeSync }>('PATCH', `/api/edges/groups/${editing.value}`, values)
      : api<{ sync: EdgeSync }>('POST', '/api/edges/groups', { name, ...values }),
  )
  if (result === undefined) return
  const message = editing.value ? `Die Gruppe „${name}“ ist geändert. eas richtet sich beim nächsten Abgleich danach.` : `Die Gruppe „${name}“ ist angelegt. eas startet ihre Server beim nächsten Abgleich.`
  draft.value = null
  editing.value = null
  await load()
  applySync(result.sync, message)
}

async function remove(group: EdgeGroup): Promise<void> {
  const impact = deleteImpact(group, nodes.value)
  const count = impact.servers.length
  const ok = await confirmAction({
    title: `Gruppe „${group.name}“ löschen?`,
    lines: count === 0
      ? ['Die Gruppe hat keine Server. eas legt für sie keine mehr an.']
      : [
          `Die Gruppe hat ${count} Server mit zusammen ${formatCount(impact.listeners)} Hörern. Sie bekommen keine neuen Hörer mehr und werden entfernt, sobald sie leer sind.`,
          data.value ? drainSentence(data.value.settings) : '',
        ].filter(Boolean),
    items: impact.servers.map((s) => (s.listeners === null ? `${s.hostname} (Hörer unbekannt)` : `${s.hostname} (${formatCount(s.listeners)} Hörer)`)),
    confirmLabel: 'Gruppe löschen',
    tone: 'danger',
  })
  if (!ok) return
  saved.value = null
  const result = await rowAction.run(() => api<{ message: string; sync: EdgeSync }>('DELETE', `/api/edges/groups/${group.name}`))
  if (result === undefined) return
  if (editing.value === group.name) draft.value = null
  await load()
  applySync(result.sync, result.message)
}

async function writeAgain(): Promise<void> {
  saved.value = null
  const result = await rowAction.run(() => api<{ sync: EdgeSync }>('POST', '/api/edges/sync'))
  if (result === undefined) return
  applySync(result.sync, 'Die Gruppen stehen wieder in Consul.')
}

onMounted(() => (stopPolling = startPolling(load)))
onUnmounted(() => stopPolling?.())
</script>

<template>
  <PageTitle title="Edge-Server" lead="Edge-Server liefern die Streams an die Hörer aus. Jede Gruppe wächst und schrumpft mit der Last; den Auf- und Abbau erledigt der Dienst eas." />
  <ErrorAlert title="Der Stand lässt sich nicht laden" :message="loadError" />
  <ErrorAlert :message="rowAction.error.value" />
  <div v-if="saved" class="bc-alert bc-alert--ok" role="status"><p class="bc-alert__title">Erledigt</p><p>{{ saved }}</p></div>

  <div v-if="sync?.state === 'off'" class="bc-alert bc-alert--warn" data-testid="edge-off">
    <p class="bc-alert__title">Edge-Server sind nicht eingerichtet</p>
    <p>{{ sync.message }}</p>
  </div>
  <div v-if="sync?.state === 'failed'" class="bc-alert bc-alert--bad" role="alert">
    <p class="bc-alert__title">Consul hat die Gruppen nicht bekommen</p>
    <p>{{ sync.message }}</p>
    <p v-if="sync.written_at" class="rp-muted">Zuletzt geschrieben: {{ formatDateTime(sync.written_at) }}</p>
    <p><button class="bc-button bc-button--secondary" type="button" data-testid="edge-sync" :disabled="rowAction.busy.value" @click="writeAgain"><RefreshCw aria-hidden="true" /> Erneut nach Consul schreiben</button></p>
  </div>
  <div v-if="data && sync?.state !== 'off' && data.certificate.message" class="bc-alert" :class="data.certificate.state === 'expiring' ? 'bc-alert--warn' : 'bc-alert--bad'" role="alert" data-testid="edge-certificate">
    <p class="bc-alert__title">{{ certificateTitle }}</p>
    <p>{{ data.certificate.message }}</p>
    <p v-if="data.certificate.not_after" class="rp-muted">Gültig bis: {{ formatDateTime(data.certificate.not_after) }}</p>
  </div>
  <div v-if="eas && (eas.state === 'stale' || eas.state === 'never')" class="bc-alert bc-alert--warn" role="alert">
    <p class="bc-alert__title">{{ eas.state === 'stale' ? 'eas meldet sich nicht' : 'Noch kein Stand von eas' }}</p>
    <p>{{ eas.message }}</p>
    <p v-if="eas.last_report_at" class="rp-muted">Letzte Meldung: {{ formatDateTime(eas.last_report_at) }}</p>
  </div>
  <div v-if="data && data.problems.length" class="bc-alert bc-alert--warn" role="alert">
    <p class="bc-alert__title">{{ data.problems.length === 1 ? 'eas meldet eine Störung' : `eas meldet ${data.problems.length} Störungen` }}</p>
    <ul class="rp-edge-problems"><li v-for="problem in data.problems" :key="problem">{{ problem }}</li></ul>
  </div>

  <section v-if="draft" class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">{{ editing ? `Gruppe „${editing}“ bearbeiten` : 'Neue Gruppe' }}</h2></div>
    <form ref="draftForm" @submit.prevent="save">
      <div class="bc-panel__body">
        <ErrorAlert title="Nicht gespeichert" :message="error" />
        <div class="bc-formgrid">
          <label for="edge-name">Name</label>
          <div>
            <input id="edge-name" v-model="draft.name" class="bc-input rp-mono" required maxlength="32" :disabled="!!editing" :aria-invalid="!!fields.name" :aria-describedby="describedBy(fields.name, 'edge-name', 'edge-name-hint')" />
            <FieldError for-id="edge-name" :message="fields.name" />
            <p id="edge-name-hint" class="rp-hint">Steht in den Namen der Server, etwa edge-{{ draft.name || 'nord' }}-a1b2c3d4. Später nicht mehr änderbar.</p>
          </div>
          <label for="edge-server-type">Servertyp</label>
          <div>
            <input id="edge-server-type" v-model="draft.server_type" class="bc-input rp-mono" required maxlength="32" placeholder="cpx21" :aria-invalid="!!fields.server_type" :aria-describedby="describedBy(fields.server_type, 'edge-server-type', 'edge-server-type-hint')" />
            <FieldError for-id="edge-server-type" :message="fields.server_type" />
            <p id="edge-server-type-hint" class="rp-hint">So wie der Anbieter ihn nennt. Gilt für Server, die neu starten.</p>
          </div>
          <label for="edge-location">Standort</label>
          <div>
            <input id="edge-location" v-model="draft.location" class="bc-input rp-mono" required maxlength="32" placeholder="fsn1" :aria-invalid="!!fields.location" :aria-describedby="describedBy(fields.location, 'edge-location')" />
            <FieldError for-id="edge-location" :message="fields.location" />
          </div>
          <label for="edge-capacity-tx">Bandbreite zum Senden</label>
          <div>
            <div class="bc-addon"><input id="edge-capacity-tx" v-model.number="draft.capacity_tx_mbit" class="bc-input" type="number" min="1" max="100000" required :aria-invalid="!!fields.capacity_tx_mbit" :aria-describedby="describedBy(fields.capacity_tx_mbit, 'edge-capacity-tx', 'edge-capacity-tx-hint')" /><span>Mbit/s</span></div>
            <FieldError for-id="edge-capacity-tx" :message="fields.capacity_tx_mbit" />
            <p id="edge-capacity-tx-hint" class="rp-hint">Was ein Server dieser Gruppe verlässlich ausliefert. Daran misst eas die Auslastung.</p>
          </div>
          <label for="edge-capacity-rx">Bandbreite zum Empfangen</label>
          <div>
            <div class="bc-addon"><input id="edge-capacity-rx" v-model.number="draft.capacity_rx_mbit" class="bc-input" type="number" min="1" max="100000" required :aria-invalid="!!fields.capacity_rx_mbit" :aria-describedby="describedBy(fields.capacity_rx_mbit, 'edge-capacity-rx')" /><span>Mbit/s</span></div>
            <FieldError for-id="edge-capacity-rx" :message="fields.capacity_rx_mbit" />
          </div>
          <label for="edge-scale-up">Ausbau ab</label>
          <div>
            <div class="bc-addon"><input id="edge-scale-up" v-model.number="draft.scale_up_percent" class="bc-input" type="number" min="2" max="100" required :aria-invalid="!!fields.scale_up_percent" :aria-describedby="describedBy(fields.scale_up_percent, 'edge-scale-up', 'edge-scale-up-hint')" /><span>%</span></div>
            <FieldError for-id="edge-scale-up" :message="fields.scale_up_percent" />
            <p id="edge-scale-up-hint" class="rp-hint">Liegt die Auslastung der aktiven Server darüber, kommt ein Server dazu.</p>
          </div>
          <label for="edge-scale-down">Abbau unter</label>
          <div>
            <div class="bc-addon"><input id="edge-scale-down" v-model.number="draft.scale_down_percent" class="bc-input" type="number" min="1" max="99" required :aria-invalid="!!fields.scale_down_percent" :aria-describedby="describedBy(fields.scale_down_percent, 'edge-scale-down', 'edge-scale-down-hint')" /><span>%</span></div>
            <FieldError for-id="edge-scale-down" :message="fields.scale_down_percent" />
            <p id="edge-scale-down-hint" class="rp-hint">Liegt die Auslastung darunter, läuft der Server mit den wenigsten Hörern aus.</p>
          </div>
          <label for="edge-min-active">Mindestens aktiv</label>
          <div>
            <div class="bc-addon"><input id="edge-min-active" v-model.number="draft.min_active" class="bc-input" type="number" min="1" max="100" required :aria-invalid="!!fields.min_active" :aria-describedby="describedBy(fields.min_active, 'edge-min-active')" /><span>Server</span></div>
            <FieldError for-id="edge-min-active" :message="fields.min_active" />
          </div>
          <label for="edge-max-nodes">Höchstens Server</label>
          <div>
            <div class="bc-addon"><input id="edge-max-nodes" v-model.number="draft.max_nodes" class="bc-input" type="number" min="1" max="100" required :aria-invalid="!!fields.max_nodes" :aria-describedby="describedBy(fields.max_nodes, 'edge-max-nodes', 'edge-max-nodes-hint')" /><span>Server</span></div>
            <FieldError for-id="edge-max-nodes" :message="fields.max_nodes" />
            <p id="edge-max-nodes-hint" class="rp-hint">Obergrenze der Kosten: Mehr Server startet eas für diese Gruppe nie, Reserve eingerechnet.</p>
          </div>
          <label for="edge-min-spare">Reserve mindestens</label>
          <div>
            <div class="bc-addon"><input id="edge-min-spare" v-model.number="draft.min_spare" class="bc-input" type="number" min="0" max="100" required :aria-invalid="!!fields.min_spare" :aria-describedby="describedBy(fields.min_spare, 'edge-min-spare', 'edge-min-spare-hint')" /><span>Server</span></div>
            <FieldError for-id="edge-min-spare" :message="fields.min_spare" />
            <p id="edge-min-spare-hint" class="rp-hint">So viele fertige Server stehen bereit und übernehmen sofort, wenn die Last steigt.</p>
          </div>
          <label for="edge-max-spare">Reserve höchstens</label>
          <div>
            <div class="bc-addon"><input id="edge-max-spare" v-model.number="draft.max_spare" class="bc-input" type="number" min="0" max="100" required :aria-invalid="!!fields.max_spare" :aria-describedby="describedBy(fields.max_spare, 'edge-max-spare', 'edge-max-spare-hint')" /><span>Server</span></div>
            <FieldError for-id="edge-max-spare" :message="fields.max_spare" />
            <p id="edge-max-spare-hint" class="rp-hint">Ein Server, der ausgelaufen ist, bleibt bis zu dieser Zahl als Reserve stehen.</p>
          </div>
        </div>
      </div>
      <div class="bc-panel__foot">
        <button class="bc-button bc-button--secondary" type="button" @click="draft = null">Abbrechen</button>
        <button class="bc-button" type="submit" :disabled="busy">Speichern</button>
      </div>
    </form>
  </section>

  <section class="bc-panel" data-testid="edge-groups">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Knotengruppen</h2>
      <button v-if="!draft" ref="createButton" class="bc-button" type="button" data-testid="edge-group-new" @click="edit(null)">Neue Gruppe</button>
    </div>
    <p v-if="!data && !loadError" class="rp-loading bc-panel__body" role="status">Lade die Gruppen …</p>
    <p v-else-if="data && groups.length === 0" class="rp-empty">Noch keine Gruppe. Mit „Neue Gruppe“ legst du fest, wie groß die Server sind und zwischen welchen Grenzen ihre Zahl der Last folgt.</p>
    <div v-else-if="data" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Gruppe</th><th class="bc-hide-narrow">Server</th><th class="bc-hide-narrow">Auslastung</th><th class="bc-hide-narrow">Grenzen</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="group in groups" :key="group.name">
            <td>
              <span class="bc-row-title"><StatusIcon :state="groupState(group).state" :label="groupState(group).label" /> {{ group.name }}</span>
              <span class="bc-row-sub">
                <span class="rp-mono rp-edge-kind">{{ group.server_type }} · {{ group.location }}</span><span class="bc-only-narrow"> · {{ groupCounts(group) }}<template v-if="group.status?.usage_percent != null"> · {{ group.status.usage_percent }} %</template></span>
              </span>
              <span v-if="group.status?.message" class="bc-row-sub">{{ group.status.message }}</span>
            </td>
            <td class="bc-hide-narrow">{{ groupCounts(group) }}</td>
            <td class="bc-hide-narrow">
              <span class="bc-row-title">{{ group.status?.usage_percent != null ? `${group.status.usage_percent} %` : '–' }}</span>
              <span class="bc-row-sub">Ausbau ab {{ group.scale_up_percent }} %, Abbau unter {{ group.scale_down_percent }} %</span>
            </td>
            <td class="bc-hide-narrow">
              <span class="bc-row-title">{{ group.min_active }} bis {{ group.max_nodes }} Server</span>
              <span class="bc-row-sub">Reserve {{ group.min_spare === group.max_spare ? group.min_spare : `${group.min_spare} bis ${group.max_spare}` }} · {{ formatCount(group.capacity_tx_mbit) }} Mbit/s je Server</span>
            </td>
            <td>
              <div class="bc-row-actions">
                <button class="bc-button bc-button--icon" type="button" :title="`Gruppe ${group.name} bearbeiten`" :data-testid="`edge-group-edit-${group.name}`" @click="edit(group)">
                  <Pencil aria-hidden="true" /><span class="bc-sr">Gruppe {{ group.name }} bearbeiten</span>
                </button>
                <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`Gruppe ${group.name} löschen`" :data-testid="`edge-group-delete-${group.name}`" :disabled="rowAction.busy.value" @click="remove(group)">
                  <Trash2 aria-hidden="true" /><span class="bc-sr">Gruppe {{ group.name }} löschen</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="data" class="rp-hint bc-panel__body">{{ drainSentence(data.settings) }} Diese Fristen stehen in den Einstellungen unter „Edge-Server“.</p>
  </section>

  <section class="bc-panel" data-testid="edge-nodes">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Server</h2>
      <p v-if="eas?.last_report_at" class="rp-muted">Stand: {{ formatDateTime(eas.last_report_at) }}</p>
    </div>
    <p v-if="!data && !loadError" class="rp-loading bc-panel__body" role="status">Lade die Server …</p>
    <p v-else-if="data && nodes.length === 0" class="rp-empty">Es läuft kein Edge-Server. Die Hörer bekommen ihre Streams vom Origin.</p>
    <div v-else-if="data" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Server</th><th class="bc-hide-narrow">Zustand</th><th class="bc-hide-narrow">Hörer</th><th class="bc-hide-narrow">Senden</th><th class="bc-hide-narrow">Seit</th></tr></thead>
        <tbody>
          <tr v-for="node in nodes" :key="node.hostname">
            <td>
              <span class="bc-row-title rp-mono"><span class="bc-only-narrow rp-edge-state"><StatusIcon :state="nodeState(node).state" :label="nodeState(node).label" /></span>{{ node.hostname }}</span>
              <span class="bc-row-sub">
                {{ node.group }}<template v-if="node.addresses.length"> · <span class="rp-mono">{{ node.addresses.join(' · ') }}</span></template>
                <span class="bc-only-narrow"> · {{ nodeSummary(node) }}</span>
              </span>
              <span v-if="node.message" class="bc-row-sub">{{ node.message }}</span>
            </td>
            <td class="bc-hide-narrow"><StatusIcon :state="nodeState(node).state" :label="nodeState(node).label" show-label /></td>
            <td class="bc-hide-narrow">{{ formatCount(node.listeners) }}</td>
            <td class="bc-hide-narrow">
              <span class="bc-row-title">{{ formatMbit(node.tx_bps) }}</span>
              <span v-if="nodeUsage(node, groups) !== null" class="bc-row-sub">{{ nodeUsage(node, groups) }} % der Bandbreite</span>
            </td>
            <td class="bc-hide-narrow">{{ formatDateTime(node.since) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
