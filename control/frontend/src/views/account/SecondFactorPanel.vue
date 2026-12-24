<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { Download } from '@lucide/vue'
import CopyField from '@/components/CopyField.vue'
import ErrorAlert from '@/components/ErrorAlert.vue'
import FieldError from '@/components/FieldError.vue'
import QrCode from '@/components/QrCode.vue'
import StatusIcon from '@/components/StatusIcon.vue'
import { api } from '@/api'
import { describedBy } from '@/lib/fieldError'
import { useForm } from '@/lib/useForm'
import { loadSession, session } from '@/session'

/** Wofür das Passwort gerade gebraucht wird. */
type Step = 'begin' | 'renew' | 'disable'

const STEPS: Record<Step, { button: string; hint: string; error: string }> = {
  begin: { button: 'Einrichten', hint: 'Zur Sicherheit fragt die Plattform vorher dein Passwort ab.', error: 'Einrichtung nicht gestartet' },
  renew: { button: 'Neue Codes erzeugen', hint: 'Die bisherigen Wiederherstellungscodes gelten danach nicht mehr.', error: 'Codes nicht erneuert' },
  disable: { button: 'Zweiten Faktor ausschalten', hint: 'Zum Anmelden genügt danach wieder dein Passwort.', error: 'Zweiter Faktor nicht ausgeschaltet' },
}

const state = computed(() => session.user?.second_factor)
const chosen = ref<Step | null>(null)
const step = computed<Step | null>(() => chosen.value ?? (state.value?.enabled ? null : 'begin'))
const password = ref('')
const setup = ref<{ secret: string; uri: string } | null>(null)
const code = ref('')
const recoveryCodes = ref<string[] | null>(null)
const message = ref<string | null>(null)
const confirmation = useForm()
const activation = useForm()
/** In Vierergruppen, damit sich der Schlüssel abtippen lässt; Apps überlesen die Leerzeichen. */
const readableSecret = computed(() => setup.value?.secret.replace(/(.{4})(?=.)/g, '$1 ') ?? '')
const codesLeft = computed(() => {
  const left = state.value?.recovery_codes_left ?? 0
  if (left === 0) return 'Alle Wiederherstellungscodes sind verbraucht. Erzeuge neue, damit du auch ohne dein Telefon hineinkommst.'

  return left === 1 ? 'Noch 1 Wiederherstellungscode ist offen.' : `Noch ${left} Wiederherstellungscodes sind offen.`
})

async function focus(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

function choose(next: Step | null): void {
  chosen.value = next
  password.value = ''
  message.value = null
  confirmation.error.value = null
  confirmation.fields.value = {}
  if (next) void focus('factor-password')
}

async function confirm(): Promise<void> {
  const current = step.value
  if (!current) return
  message.value = null
  const body = { current_password: password.value }
  if (current === 'begin') {
    setup.value = await confirmation.run(() => api<{ secret: string; uri: string }>('POST', '/api/account/second-factor/begin', body)) ?? null
    if (setup.value) void focus('factor-code')
  } else if (current === 'renew') {
    recoveryCodes.value = (await confirmation.run(() => api<{ recovery_codes: string[] }>('POST', '/api/account/second-factor/recovery-codes', body)))?.recovery_codes ?? null
  } else {
    message.value = (await confirmation.run(() => api<{ message: string }>('POST', '/api/account/second-factor/disable', body)))?.message ?? null
  }
  if (confirmation.error.value) return
  password.value = ''
  chosen.value = null
  if (current !== 'begin') await loadSession(true)
}

async function activate(): Promise<void> {
  const result = await activation.run(() => api<{ recovery_codes: string[] }>('POST', '/api/account/second-factor', { code: code.value }))
  code.value = ''
  if (!result) {
    // Abgelaufen: Der Schlüssel auf dem Bildschirm gilt nicht mehr, die Einrichtung beginnt von vorn.
    if (activation.code.value === 'second_factor_setup_expired') setup.value = null
    return
  }
  setup.value = null
  recoveryCodes.value = result.recovery_codes
  await loadSession(true)
}

function cancelSetup(): void {
  setup.value = null
  code.value = ''
  activation.error.value = null
}

function download(): void {
  const name = session.meta?.platform_name ?? 'Radio-Plattform'
  const lines = [`Wiederherstellungscodes für ${name}`, `Konto: ${session.user?.email ?? ''}`, 'Jeder Code gilt ein Mal.', '', ...(recoveryCodes.value ?? []), '']
  const url = URL.createObjectURL(new Blob([lines.join('\r\n')], { type: 'text/plain;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = 'recovery-codes.txt'
  link.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <section class="bc-panel">
    <div class="bc-panel__head">
      <h2 class="bc-panel__title">Zweiter Faktor</h2>
      <StatusIcon :state="state?.enabled ? 'ok' : 'off'" :label="state?.enabled ? 'eingeschaltet' : 'ausgeschaltet'" show-label />
    </div>
    <div class="bc-panel__body rp-stack">
      <ErrorAlert title="Zweiter Faktor nicht eingeschaltet" :message="activation.error.value" />
      <div v-if="message" class="bc-alert bc-alert--ok" role="status"><p>{{ message }}</p></div>

      <template v-if="recoveryCodes">
        <div class="bc-alert bc-alert--warn" role="status">
          <p class="bc-alert__title">Bewahre diese Wiederherstellungscodes auf</p>
          <p>Damit kommst du hinein, wenn dein Telefon weg ist. Jeder Code gilt ein Mal. Die Plattform zeigt sie nur jetzt.</p>
        </div>
        <ul class="rp-recovery">
          <li v-for="item in recoveryCodes" :key="item"><code class="rp-mono" data-testid="recovery-code">{{ item }}</code></li>
        </ul>
        <div class="rp-actions">
          <button class="bc-button" type="button" data-testid="recovery-done" @click="recoveryCodes = null">Codes sind aufbewahrt</button>
          <button class="bc-button bc-button--secondary" type="button" @click="download"><Download aria-hidden="true" />Als Textdatei speichern</button>
        </div>
      </template>

      <template v-else-if="setup">
        <ol class="rp-factor-steps">
          <li>
            <p>Öffne deine Authenticator-App und scanne den Code. Es geht mit jeder App für Einmalcodes, auch mit vielen Passwortmanagern.</p>
            <QrCode :value="setup.uri" label="QR-Code für die Authenticator-App" />
            <p class="rp-hint">Bist du gerade am Telefon? <a :href="setup.uri" data-testid="open-app">Direkt in der App öffnen</a>. Oder gib diesen Schlüssel von Hand ein:</p>
            <CopyField :value="readableSecret" label="Schlüssel" />
          </li>
          <li>
            <form class="rp-stack" data-testid="factor-code-form" @submit.prevent="activate">
              <div>
                <label for="factor-code">Code aus der App</label>
                <input id="factor-code" v-model="code" class="bc-input rp-factor-code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required :aria-invalid="!!activation.fields.value.code" :aria-describedby="describedBy(activation.fields.value.code, 'factor-code')" />
                <FieldError for-id="factor-code" :message="activation.fields.value.code" />
              </div>
              <div class="rp-actions">
                <button class="bc-button" type="submit" :disabled="activation.busy.value">Einschalten</button>
                <button class="bc-button bc-button--secondary" type="button" @click="cancelSetup">Abbrechen</button>
              </div>
            </form>
          </li>
        </ol>
      </template>

      <template v-else>
        <p v-if="state?.enabled" style="margin: 0">Beim Anmelden fragt die Plattform nach dem Passwort einen Code aus deiner Authenticator-App ab. {{ codesLeft }}</p>
        <p v-else style="margin: 0">Mit einem zweiten Faktor reicht ein gestohlenes Passwort nicht zum Anmelden: Die Plattform fragt zusätzlich einen Code aus einer App auf deinem Telefon ab.</p>

        <form v-if="step" class="rp-stack" data-testid="factor-password-form" @submit.prevent="confirm">
          <ErrorAlert :title="STEPS[step].error" :message="confirmation.error.value" />
          <input type="text" autocomplete="username" :value="session.user?.email" hidden readonly />
          <div>
            <label for="factor-password">Aktuelles Passwort</label>
            <input id="factor-password" v-model="password" class="bc-input rp-factor-password" type="password" autocomplete="current-password" required :aria-invalid="!!confirmation.fields.value.current_password" :aria-describedby="describedBy(confirmation.fields.value.current_password, 'factor-password', 'factor-password-hint')" />
            <FieldError for-id="factor-password" :message="confirmation.fields.value.current_password" />
            <p id="factor-password-hint" class="rp-hint">{{ STEPS[step].hint }}</p>
          </div>
          <div class="rp-actions">
            <button :class="['bc-button', { 'bc-button--danger': step === 'disable' }]" type="submit" :disabled="confirmation.busy.value">{{ STEPS[step].button }}</button>
            <button v-if="chosen" class="bc-button bc-button--secondary" type="button" @click="choose(null)">Abbrechen</button>
          </div>
        </form>
        <div v-else class="rp-actions">
          <button class="bc-button bc-button--secondary" type="button" data-testid="renew-codes" @click="choose('renew')">Neue Wiederherstellungscodes</button>
          <button class="bc-button bc-button--danger" type="button" data-testid="disable-factor" @click="choose('disable')">Ausschalten</button>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.rp-factor-steps { display: grid; gap: 24px; margin: 0; padding-left: 1.4em; }
.rp-factor-steps > li > p:first-child { margin: 0 0 12px; }
.rp-factor-steps .rp-hint { margin: 12px 0; }
.rp-factor-code { max-width: 14rem; letter-spacing: .12em; }
.rp-factor-password { max-width: 24rem; }
.rp-recovery { display: grid; grid-template-columns: repeat(auto-fill, minmax(13rem, 1fr)); gap: 8px 24px; margin: 0; padding: 0; list-style: none; }
.rp-recovery code { font-size: 15px; user-select: all; white-space: nowrap; }
</style>
