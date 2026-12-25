<script setup lang="ts">
import { LinkOff } from '@lucide/vue'
import AddressText from '@/components/AddressText.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { formatDateTime } from '@/format'
import { periodLabel, type ReportShare } from '@/lib/reports'

defineProps<{ shares: ReportShare[]; manage: boolean }>()
defineEmits<{ revoke: [share: ReportShare] }>()

function state(item: ReportShare): { state: 'ok' | 'off'; label: string } {
  if (item.revoked_at) return { state: 'off', label: `Zurückgezogen am ${formatDateTime(item.revoked_at)}` }
  if (!item.active) return { state: 'off', label: `Abgelaufen am ${formatDateTime(item.expires_at)}` }
  return { state: 'ok', label: `Gültig bis ${formatDateTime(item.expires_at)}` }
}
</script>

<template>
  <div class="bc-table-wrap">
    <table class="bc-table">
      <thead><tr><th>Freigabe</th><th class="bc-hide-narrow">Monat</th><th class="bc-hide-narrow">Zustand</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
      <tbody>
        <tr v-for="item in shares" :key="item.id">
          <td>
            <span class="bc-row-title"><AddressText :text="item.label ?? 'Ohne Bezeichnung'" /></span>
            <span class="bc-row-sub">{{ item.by_mail ? 'Monatsmail vom' : `angelegt von ${item.created_by} am` }} {{ formatDateTime(item.created_at) }}<span class="bc-only-narrow"> · {{ periodLabel(item.period) }} · {{ state(item).label }}</span></span>
          </td>
          <td class="bc-hide-narrow">{{ periodLabel(item.period) }}</td>
          <td class="bc-hide-narrow"><StatusIcon v-bind="state(item)" show-label /></td>
          <td>
            <div v-if="manage && item.active" class="bc-row-actions">
              <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`Freigabe ${item.label ?? ''} zurückziehen`" @click="$emit('revoke', item)">
                <LinkOff aria-hidden="true" /><span class="bc-sr">Freigabe {{ item.label ?? '' }} zurückziehen</span>
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
