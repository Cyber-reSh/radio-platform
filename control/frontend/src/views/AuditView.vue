<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import { api, errorMessage } from '@/api'
import { formatDateTime } from '@/format'
import type { AuditEntry } from '@/types'

/** Lesbare Namen der Vorgänge; unbekannte erscheinen mit ihrem Kürzel. */
const ACTIONS: Record<string, string> = {
  'setup.completed': 'Ersteinrichtung abgeschlossen',
  'auth.login': 'Angemeldet',
  'password.reset_requested': 'Link zum Zurücksetzen angefordert',
  'password.reset': 'Passwort neu gesetzt',
  'setting.changed': 'Einstellung geändert',
  'setting.reset': 'Einstellung auf Vorgabe gesetzt',
  'invitation.created': 'Eingeladen',
  'invitation.accepted': 'Einladung angenommen',
  'member.added': 'Ins Team aufgenommen',
  'member.role_changed': 'Rolle geändert',
  'member.removed': 'Aus dem Team entfernt',
  'station.created': 'Sender angelegt',
  'station.updated': 'Sender geändert',
  'station.source_password_changed': 'Quell-Passwort erneuert',
  'station.stream_updated': 'Stream geändert',
  'station.fallback_uploaded': 'Ersatzprogramm hochgeladen',
  'station.fallback_removed': 'Ersatzprogramm entfernt',
  'station.relay_created': 'Senden an fremden Server eingerichtet',
  'station.relay_updated': 'Senden an fremden Server geändert',
  'station.relay_deleted': 'Senden an fremden Server entfernt',
  'station.source_format_mismatch': 'Zuspielung kommt in anderem Format',
  'station.source_format_matches': 'Zuspielung kommt wieder im eingetragenen Format',
  'sound.applied': 'Klang auf Sendung übernommen',
  'sound.enabled': 'Klangbearbeitung eingeschaltet',
  'sound.disabled': 'Klangbearbeitung ausgeschaltet',
  'sound.switch_planned': 'Umstellung des Klangs geplant',
  'sound.switch_cancelled': 'Geplante Umstellung abgebrochen',
  'sound.switch_expired': 'Geplante Umstellung verfallen',
  'stream_template.created': 'Stream-Format angelegt',
  'stream_template.updated': 'Stream-Format geändert',
}

const route = useRoute()
const events = ref<AuditEntry[] | null>(null)
const hasMore = ref(false)
const page = ref(1)
const error = ref<string | null>(null)

function details(entry: AuditEntry): string {
  const parts: string[] = []
  if (entry.subject_id) parts.push(entry.subject_id)
  const data = entry.data ?? {}
  if ('old' in data || 'new' in data) parts.push(`${JSON.stringify(data.old)} → ${JSON.stringify(data.new)}`)
  else if (Array.isArray(data.fields)) parts.push(`Felder: ${(data.fields as string[]).join(', ')}`)
  return parts.join(' · ')
}

async function load(): Promise<void> {
  page.value = Math.max(1, Number(route.query.page ?? 1) || 1)
  error.value = null
  try {
    const result = await api<{ events: AuditEntry[]; has_more: boolean }>('GET', `/api/audit?page=${page.value}`)
    events.value = result.events
    hasMore.value = result.has_more
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(() => route.query.page, load, { immediate: true })
</script>

<template>
  <PageTitle title="Protokoll" lead="Wer hat wann was geändert. Neueste Einträge zuerst." />
  <ErrorAlert :message="error" />
  <section class="bc-panel">
    <p v-if="!events && !error" class="rp-loading bc-panel__body" role="status">Lade das Protokoll …</p>
    <p v-else-if="events && events.length === 0" class="rp-empty">{{ page > 1 ? 'Auf dieser Seite stehen keine Einträge mehr.' : 'Noch keine Einträge. Jede Änderung an Sendern, Vorlagen, Einstellungen und Konten erscheint hier.' }}</p>
    <div v-else-if="events" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Vorgang</th><th class="bc-hide-narrow">Wer</th><th class="bc-hide-narrow">Wann</th><th class="bc-hide-narrow">Einzelheiten</th></tr></thead>
        <tbody>
          <tr v-for="entry in events" :key="entry.id">
            <td>
              <span class="bc-row-title">{{ ACTIONS[entry.action] ?? entry.action }}</span>
              <span class="bc-row-sub">{{ entry.subject_type ?? '' }}<span class="bc-only-narrow"> · {{ entry.actor ?? 'System' }} · {{ formatDateTime(entry.created_at) }}<template v-if="details(entry)"> · {{ details(entry) }}</template></span></span>
            </td>
            <td class="bc-hide-narrow">{{ entry.actor ?? 'System' }}</td>
            <td class="bc-hide-narrow">{{ formatDateTime(entry.created_at) }}</td>
            <td class="bc-hide-narrow rp-mono">{{ details(entry) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <nav class="bc-pagination" aria-label="Seiten">
      <span>Seite {{ page }}</span>
      <span style="flex: 1"></span>
      <RouterLink v-if="page > 1" :to="{ query: { page: page - 1 } }">Zurück</RouterLink>
      <RouterLink v-if="hasMore" :to="{ query: { page: page + 1 } }">Weiter</RouterLink>
    </nav>
  </section>
</template>
