<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Pencil, Plus, Trash2, X } from '@lucide/vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import SchedulePublication from './SchedulePublication.vue'
import { api, errorMessage } from '@/api'
import { useForm } from '@/lib/useForm'
import { useFormFocus } from '@/lib/formFocus'
import { confirmAction } from '@/lib/confirm'
import { WEEKDAYS, isoDate } from '@/lib/stats'
import type { StationDetail } from '@/types'

interface Slot { weekday: number; start: string; end: string; valid_from: string | null; valid_until: string | null }
interface ShowExceptionItem { id: string; kind: 'moved' | 'cancelled' | 'extra'; cancelled_date: string | null; start: string | null; end: string | null; note: string | null }
interface Show { id: string; name: string; description: string | null; slots: Slot[]; exceptions: ShowExceptionItem[] }
interface Occurrence { show_id: string; show: string; start: string; end: string }

const props = defineProps<{ station: StationDetail; manage: boolean }>()
const shows = ref<Show[] | null>(null)
const week = ref<Occurrence[]>([])
const weekStart = ref(monday(new Date()))
const error = ref<string | null>(null)
const editing = ref<{ id: string | null; name: string; description: string; slots: Slot[] } | null>(null)
const exceptionFor = ref<Show | null>(null)
const exception = ref({ kind: 'cancelled' as 'cancelled' | 'moved' | 'extra', cancelled_date: '', start: '', end: '', note: '' })
const form = useForm()
const exceptionForm = useForm()
const showFields = ref<HTMLElement | null>(null)
const createButton = ref<HTMLElement | null>(null)
const exceptionFields = ref<HTMLElement | null>(null)
useFormFocus(() => editing.value, showFields, createButton)
useFormFocus(() => exceptionFor.value, exceptionFields)

const base = computed(() => `/api/stations/${props.station.slug}`)
const time = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit' })
const day = new Intl.DateTimeFormat('de-DE', { weekday: 'long', day: '2-digit', month: '2-digit' })
const short = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })

const days = computed(() => Array.from({ length: 7 }, (_, i) => {
  const date = new Date(weekStart.value.getFullYear(), weekStart.value.getMonth(), weekStart.value.getDate() + i)
  const key = isoDate(date)
  return { key, label: day.format(date), items: week.value.filter((o) => isoDate(new Date(o.start)) === key) }
}))

function monday(date: Date): Date {
  const d = new Date(date.getFullYear(), date.getMonth(), date.getDate())
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  return d
}

function slotText(slot: Slot): string {
  const range = `${WEEKDAYS[slot.weekday - 1]} ${slot.start}–${slot.end}${slot.end < slot.start ? ' (bis zum Folgetag)' : ''}`
  const validity = [slot.valid_from ? `ab ${slot.valid_from}` : '', slot.valid_until ? `bis ${slot.valid_until}` : ''].filter(Boolean).join(' ')
  return validity ? `${range}, ${validity}` : range
}

function exceptionText(item: ShowExceptionItem): string {
  const when = (value: string | null): string => (value ? short.format(new Date(value)) : '')
  if (item.kind === 'cancelled') return `Fällt aus am ${item.cancelled_date}`
  if (item.kind === 'moved') return `Am ${item.cancelled_date} verlegt auf ${when(item.start)} bis ${when(item.end)}`
  return `Zusätzlich ${when(item.start)} bis ${when(item.end)}`
}

async function load(): Promise<void> {
  error.value = null
  try {
    const to = new Date(weekStart.value.getFullYear(), weekStart.value.getMonth(), weekStart.value.getDate() + 6)
    const [list, programme] = await Promise.all([
      api<{ shows: Show[] }>('GET', `${base.value}/shows`),
      api<{ occurrences: Occurrence[] }>('GET', `${base.value}/programme?from=${isoDate(weekStart.value)}&to=${isoDate(to)}`),
    ])
    shows.value = list.shows
    week.value = programme.occurrences
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function moveWeek(offset: number): void {
  weekStart.value = new Date(weekStart.value.getFullYear(), weekStart.value.getMonth(), weekStart.value.getDate() + offset * 7)
  void load()
}

function edit(show: Show | null): void {
  form.error.value = null
  editing.value = show
    ? { id: show.id, name: show.name, description: show.description ?? '', slots: show.slots.map((s) => ({ ...s })) }
    : { id: null, name: '', description: '', slots: [{ weekday: 1, start: '06:00', end: '10:00', valid_from: null, valid_until: null }] }
}

async function save(): Promise<void> {
  const current = editing.value
  if (!current) return
  const body = {
    name: current.name,
    description: current.description.trim() || null,
    slots: current.slots.map((s) => ({ ...s, valid_from: s.valid_from || null, valid_until: s.valid_until || null })),
  }
  const result = await form.run(() => (current.id
    ? api<Show>('PUT', `${base.value}/shows/${current.id}`, body)
    : api<Show>('POST', `${base.value}/shows`, body)))
  if (!result) return
  editing.value = null
  await load()
}

async function remove(show: Show): Promise<void> {
  const ok = await confirmAction({ title: 'Sendung löschen?', lines: [`${show.name} verschwindet aus dem Sendeplan, auch aus vergangenen Wochen. Die Statistik zeigt sie danach nicht mehr als Sendung.`], confirmLabel: 'Sendung löschen', tone: 'danger' })
  if (!ok) return
  try {
    await api('DELETE', `${base.value}/shows/${show.id}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
}

async function addException(): Promise<void> {
  const show = exceptionFor.value
  if (!show) return
  const e = exception.value
  const body = {
    cancelled_date: e.kind === 'extra' ? null : e.cancelled_date || null,
    start: e.kind === 'cancelled' ? null : e.start || null,
    end: e.kind === 'cancelled' ? null : e.end || null,
    note: e.note.trim() || null,
  }
  const result = await exceptionForm.run(() => api<Show>('POST', `${base.value}/shows/${show.id}/exceptions`, body))
  if (!result) return
  exceptionFor.value = null
  exception.value = { kind: 'cancelled', cancelled_date: '', start: '', end: '', note: '' }
  await load()
}

async function removeException(show: Show, item: ShowExceptionItem): Promise<void> {
  try {
    await api('DELETE', `${base.value}/shows/${show.id}/exceptions/${item.id}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
}

onMounted(load)
</script>

<template>
  <div class="bc-panel__body">
    <ErrorAlert title="Sendeplan nicht geladen" :message="error" />
    <div class="rp-stats__head">
      <h3 class="rp-subtitle">Woche ab {{ day.format(weekStart) }}</h3>
      <div class="rp-actions">
        <button class="bc-button bc-button--secondary" type="button" @click="moveWeek(-1)">Vorige Woche</button>
        <button class="bc-button bc-button--secondary" type="button" @click="moveWeek(1)">Nächste Woche</button>
      </div>
    </div>
    <p class="rp-hint">Aus dem Sendeplan zählt die Statistik Hörer je Sendung. Ausnahmen wie Ausfälle und Sondersendungen gelten für einen Tag.</p>
    <ol class="rp-week-plan" data-testid="programme-week">
      <li v-for="d in days" :key="d.key">
        <p class="rp-label">{{ d.label }}</p>
        <p v-if="d.items.length === 0" class="rp-muted">Keine Sendung</p>
        <ul v-else>
          <li v-for="item in d.items" :key="item.start + item.show_id"><span class="rp-mono">{{ time.format(new Date(item.start)) }}–{{ time.format(new Date(item.end)) }}</span> {{ item.show }}</li>
        </ul>
      </li>
    </ol>
  </div>

  <section class="bc-panel__body rp-tab-part" aria-labelledby="shows-title">
    <div class="rp-stats__head">
      <h3 id="shows-title" class="rp-subtitle">Sendungen</h3>
      <button v-if="manage && !editing" ref="createButton" class="bc-button" type="button" @click="edit(null)"><Plus aria-hidden="true" />Sendung anlegen</button>
    </div>
    <form v-if="editing" ref="showFields" class="rp-stack rp-show-form" @submit.prevent="save">
      <ErrorAlert title="Sendung nicht gespeichert" :message="form.error.value" />
      <div><label for="show-name">Name</label><input id="show-name" v-model="editing.name" class="bc-input" required maxlength="120" /></div>
      <div><label for="show-description">Beschreibung (optional)</label><textarea id="show-description" v-model="editing.description" class="bc-textarea" maxlength="2000" rows="2"></textarea></div>
      <fieldset class="rp-slots">
        <legend class="rp-label">Sendezeiten</legend>
        <div v-for="(slot, index) in editing.slots" :key="index" class="rp-slot">
          <div><label :for="`slot-day-${index}`">Tag</label><select :id="`slot-day-${index}`" v-model.number="slot.weekday" class="bc-select"><option v-for="(name, i) in WEEKDAYS" :key="name" :value="i + 1">{{ name }}</option></select></div>
          <div><label :for="`slot-start-${index}`">Beginn</label><input :id="`slot-start-${index}`" v-model="slot.start" class="bc-input" type="time" required /></div>
          <div><label :for="`slot-end-${index}`">Ende</label><input :id="`slot-end-${index}`" v-model="slot.end" class="bc-input" type="time" required /></div>
          <div><label :for="`slot-from-${index}`">Gültig ab</label><input :id="`slot-from-${index}`" v-model="slot.valid_from" class="bc-input" type="date" /></div>
          <div><label :for="`slot-until-${index}`">Gültig bis</label><input :id="`slot-until-${index}`" v-model="slot.valid_until" class="bc-input" type="date" /></div>
          <button class="bc-button bc-button--icon bc-button--secondary" type="button" :title="`Sendezeit ${index + 1} entfernen`" @click="editing.slots.splice(index, 1)"><X aria-hidden="true" /><span class="bc-sr">Sendezeit {{ index + 1 }} entfernen</span></button>
        </div>
        <button class="bc-button bc-button--secondary" type="button" @click="editing.slots.push({ weekday: 1, start: '06:00', end: '10:00', valid_from: null, valid_until: null })"><Plus aria-hidden="true" />Sendezeit hinzufügen</button>
        <p class="rp-hint">Endet eine Sendung vor ihrem Beginn, etwa 22:00 bis 02:00, läuft sie bis in den Folgetag.</p>
      </fieldset>
      <div class="rp-actions rp-actions--end">
        <button class="bc-button bc-button--secondary" type="button" @click="editing = null">Abbrechen</button>
        <button class="bc-button" type="submit" :disabled="form.busy.value">Sendung speichern</button>
      </div>
    </form>
    <p v-if="shows && shows.length === 0 && !editing" class="rp-empty" data-testid="shows-empty">
      Noch keine Sendung im Plan.{{ manage ? ' Leg die erste an, dann zeigt die Statistik Hörer je Sendung.' : '' }}
    </p>
    <div v-else-if="shows" class="bc-table-wrap">
      <table class="bc-table">
        <thead><tr><th>Sendung</th><th class="bc-hide-narrow">Sendezeiten</th><th><span class="bc-sr">Aktionen</span></th></tr></thead>
        <tbody>
          <tr v-for="show in shows" :key="show.id">
            <td>
              <span class="bc-row-title">{{ show.name }}</span>
              <span class="bc-row-sub"><span class="bc-only-narrow">{{ show.slots.map(slotText).join(' · ') }}</span><template v-if="show.description"><span class="bc-only-narrow"> · </span>{{ show.description }}</template></span>
              <ul v-if="show.exceptions.length" class="rp-exceptions">
                <li v-for="item in show.exceptions" :key="item.id">
                  {{ exceptionText(item) }}<template v-if="item.note"> ({{ item.note }})</template>
                  <button v-if="manage" class="rp-link-button" type="button" @click="removeException(show, item)">entfernen</button>
                </li>
              </ul>
            </td>
            <td class="bc-hide-narrow">
              <span v-for="slot in show.slots" :key="slotText(slot)" class="rp-slot-text">{{ slotText(slot) }}</span>
              <span v-if="show.slots.length === 0" class="rp-muted">Nur Sondertermine</span>
            </td>
            <td>
              <div v-if="manage" class="bc-row-actions">
                <button class="bc-button bc-button--secondary" type="button" @click="exceptionFor = show">Ausnahme</button>
                <button class="bc-button bc-button--icon bc-button--secondary" type="button" :title="`${show.name} bearbeiten`" @click="edit(show)"><Pencil aria-hidden="true" /><span class="bc-sr">{{ show.name }} bearbeiten</span></button>
                <button class="bc-button bc-button--icon bc-button--danger" type="button" :title="`${show.name} löschen`" @click="remove(show)"><Trash2 aria-hidden="true" /><span class="bc-sr">{{ show.name }} löschen</span></button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <form v-if="exceptionFor" ref="exceptionFields" class="rp-stack rp-show-form" @submit.prevent="addException">
      <h4 class="rp-subtitle">Ausnahme für {{ exceptionFor.name }}</h4>
      <ErrorAlert title="Ausnahme nicht gespeichert" :message="exceptionForm.error.value" />
      <div>
        <label for="exception-kind">Art</label>
        <select id="exception-kind" v-model="exception.kind" class="bc-select">
          <option value="cancelled">Fällt an einem Tag aus</option>
          <option value="moved">Wird an einem Tag verlegt</option>
          <option value="extra">Zusätzlicher Termin</option>
        </select>
      </div>
      <div v-if="exception.kind !== 'extra'"><label for="exception-date">Ausfallender Tag</label><input id="exception-date" v-model="exception.cancelled_date" class="bc-input" type="date" required /></div>
      <div v-if="exception.kind !== 'cancelled'" class="rp-grid-2">
        <div><label for="exception-start">Beginn</label><input id="exception-start" v-model="exception.start" class="bc-input" type="datetime-local" required /></div>
        <div><label for="exception-end">Ende</label><input id="exception-end" v-model="exception.end" class="bc-input" type="datetime-local" required /></div>
      </div>
      <div><label for="exception-note">Notiz (optional)</label><input id="exception-note" v-model="exception.note" class="bc-input" maxlength="200" placeholder="etwa Fußball-Übertragung" /></div>
      <div class="rp-actions rp-actions--end">
        <button class="bc-button bc-button--secondary" type="button" @click="exceptionFor = null">Abbrechen</button>
        <button class="bc-button" type="submit" :disabled="exceptionForm.busy.value">Ausnahme speichern</button>
      </div>
    </form>
  </section>

  <SchedulePublication :station="station" :manage="manage" :empty="shows?.length === 0" />
</template>
