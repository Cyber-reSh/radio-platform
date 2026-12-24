<script setup lang="ts">
import FieldError from '@/components/FieldError.vue'
import { describedBy } from '@/lib/fieldError'
import { durationHint } from '@/lib/duration'
import { SETTING_GROUPS as GROUPS } from '@/lib/settingGroups'
import { computed, onMounted, ref } from 'vue'
import OpenInvitations from '@/components/OpenInvitations.vue'
import PageTitle from '@/components/PageTitle.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import MailSentNotice from '@/components/MailSentNotice.vue'
import SwitchField from '@/components/SwitchField.vue'
import { api, errorMessage } from '@/api'
import { loadSession } from '@/session'
import { useForm } from '@/lib/useForm'
import type { Setting } from '@/types'

/** Überschriften der Gruppen nach dem ersten Teil des Schlüssels. */

const settings = ref<Setting[] | null>(null)
const drafts = ref<Record<string, unknown>>({})
const errors = ref<Record<string, string>>({})
const savedKey = ref<string | null>(null)
const loadError = ref<string | null>(null)

const groups = computed(() => {
  const result: { key: string; title: string; items: Setting[] }[] = []
  for (const setting of settings.value ?? []) {
    const group = setting.key.split('.')[0] ?? ''
    let entry = result.find((g) => g.key === group)
    if (!entry) result.push((entry = { key: group, title: GROUPS[group] ?? group, items: [] }))
    entry.items.push(setting)
  }
  return result
})

function toDraft(setting: Setting): unknown {
  return setting.type === 'list' ? (setting.value as string[]).join('\n') : setting.value
}

async function load(): Promise<void> {
  loadError.value = null
  try {
    settings.value = (await api<{ settings: Setting[] }>('GET', '/api/settings')).settings
    drafts.value = Object.fromEntries(settings.value.map((s) => [s.key, toDraft(s)]))
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}

async function save(setting: Setting, reset = false): Promise<void> {
  savedKey.value = null
  errors.value = { ...errors.value, [setting.key]: '' }
  try {
    await api('PATCH', `/api/settings/${setting.key}`, reset ? { reset: true } : { value: drafts.value[setting.key] })
    savedKey.value = setting.key
    await load()
    if (setting.key === 'platform.name') await loadSession(true)
  } catch (e) {
    errors.value = { ...errors.value, [setting.key]: errorMessage(e) }
  }
}

function defaultText(setting: Setting): string {
  if (setting.type === 'list') return (setting.default as string[]).join(', ')
  if (setting.type === 'bool') return setting.default ? 'an' : 'aus'
  const hint = durationHint(setting.default, setting.unit)
  return `${String(setting.default)}${setting.unit ? ` ${setting.unit}` : ''}${hint ? ` (${hint})` : ''}`
}

const inviteEmail = ref('')
const invited = ref<string | null>(null)
const invite = useForm()
const openInvitations = ref<InstanceType<typeof OpenInvitations> | null>(null)

async function inviteOperator(): Promise<void> {
  invited.value = null
  const result = await invite.run(() => api<{ message: string }>('POST', '/api/invitations', { email: inviteEmail.value, role: 'operator' }))
  if (!result) return
  invited.value = result.message
  inviteEmail.value = ''
  await openInvitations.value?.reload()
}

onMounted(load)
</script>

<template>
  <PageTitle title="Einstellungen" lead="Alles, was das Verhalten der Plattform bestimmt. Jede Änderung wirkt sofort und steht im Protokoll." />
  <ErrorAlert :message="loadError" />
  <p v-if="!settings && !loadError" class="rp-loading" role="status">Lade die Einstellungen …</p>

  <section v-for="group in groups" :key="group.key" class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">{{ group.title }}</h2></div>
    <div class="bc-panel__body">
      <form v-for="setting in group.items" :key="setting.key" class="rp-setting" @submit.prevent="save(setting)">
        <div class="bc-formgrid">
          <label v-if="setting.type !== 'bool'" :for="`setting-${setting.key}`">{{ setting.label }}</label>
          <span v-else class="bc-formgrid__label">{{ setting.label }}</span>
          <div>
            <select v-if="setting.allowed" :id="`setting-${setting.key}`" v-model="drafts[setting.key]" class="bc-select" :aria-invalid="!!errors[setting.key]" :aria-describedby="describedBy(errors[setting.key], `setting-${setting.key}`, `setting-${setting.key}-hint`)">
              <option v-for="option in setting.allowed" :key="option" :value="option">{{ option }}{{ setting.unit ? ` ${setting.unit}` : '' }}</option>
            </select>
            <template v-else-if="setting.type === 'int'">
              <div class="bc-addon">
                <input :id="`setting-${setting.key}`" v-model.number="drafts[setting.key]" class="bc-input" type="number" :min="setting.min ?? undefined" :max="setting.max ?? undefined" :aria-invalid="!!errors[setting.key]" :aria-describedby="describedBy(errors[setting.key], `setting-${setting.key}`, `setting-${setting.key}-hint`)" />
                <span v-if="setting.unit">{{ setting.unit }}</span>
              </div>
              <p v-if="durationHint(drafts[setting.key], setting.unit)" class="rp-hint rp-duration" data-testid="duration-hint">Das sind {{ durationHint(drafts[setting.key], setting.unit) }}.</p>
            </template>
            <textarea v-else-if="setting.type === 'list'" :id="`setting-${setting.key}`" v-model="drafts[setting.key] as string" class="bc-textarea rp-mono" rows="4" :aria-invalid="!!errors[setting.key]" :aria-describedby="describedBy(errors[setting.key], `setting-${setting.key}`, `setting-${setting.key}-hint`)"></textarea>
            <SwitchField v-else-if="setting.type === 'bool'" v-model="drafts[setting.key] as boolean" :label="setting.label" />
            <input v-else :id="`setting-${setting.key}`" v-model="drafts[setting.key]" class="bc-input" :maxlength="setting.max ?? undefined" :aria-invalid="!!errors[setting.key]" :aria-describedby="describedBy(errors[setting.key], `setting-${setting.key}`, `setting-${setting.key}-hint`)" />
            <p :id="`setting-${setting.key}-hint`" class="rp-hint">
              {{ setting.description }}
              <template v-if="setting.item_hint"> {{ setting.item_hint }}</template>
              Vorgabe: {{ defaultText(setting) }}<template v-if="setting.min !== null && setting.type === 'int'">, erlaubt {{ setting.min }} bis {{ setting.max }}</template>.
            </p>
            <FieldError :for-id="`setting-${setting.key}`" :message="errors[setting.key]" announce />
            <p v-if="savedKey === setting.key" class="rp-hint" role="status">Gespeichert.</p>
            <div class="rp-actions" style="margin-top: 8px">
              <button class="bc-button" type="submit">Speichern</button>
              <button v-if="!setting.is_default" class="bc-button bc-button--secondary" type="button" @click="save(setting, true)">Auf Vorgabe zurücksetzen</button>
            </div>
          </div>
        </div>
      </form>
    </div>
  </section>

  <section class="bc-panel">
    <div class="bc-panel__head"><h2 class="bc-panel__title">Betreiber einladen</h2></div>
    <form class="bc-panel__body" @submit.prevent="inviteOperator">
      <p style="margin-top: 0">Betreiber verwalten alle Sender, Stream-Formate und Einstellungen.</p>
      <ErrorAlert title="Einladung nicht verschickt" :message="invite.error.value" />
      <MailSentNotice title="Einladung verschickt" :message="invited" />
      <div class="bc-formgrid">
        <label for="operator-email">E-Mail-Adresse</label>
        <input id="operator-email" v-model="inviteEmail" class="bc-input" type="email" required />
      </div>
      <div class="rp-actions rp-actions--end" style="margin-top: 16px"><button class="bc-button" type="submit" :disabled="invite.busy.value">Einladung schicken</button></div>
    </form>
    <OpenInvitations ref="openInvitations" />
  </section>
</template>

<style scoped>
.rp-setting + .rp-setting { margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--bc-rule-soft); }
</style>
