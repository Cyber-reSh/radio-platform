<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { answerConfirm, confirmState } from '@/lib/confirm'

const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)

// Der native Dialog hält den Fokus im Fenster, schließt mit Escape und gibt den Fokus danach an den auslösenden Knopf zurück.
watch(
  () => confirmState.request,
  async (request) => {
    await nextTick()
    const el = dialog.value
    if (!el) return
    if (request && !el.open) {
      if (typeof el.showModal === 'function') el.showModal()
      else el.setAttribute('open', '')
      // Abbrechen bekommt den Fokus: Ein versehentliches Enter löst nichts aus.
      cancelButton.value?.focus()
    } else if (!request && el.open) {
      if (typeof el.close === 'function') el.close()
      else el.removeAttribute('open')
    }
  },
)

function onCancel(event: Event): void {
  event.preventDefault()
  answerConfirm(false)
}
</script>

<template>
  <dialog ref="dialog" class="rp-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-body" data-testid="confirm-dialog" @cancel="onCancel">
    <div v-if="confirmState.request" class="bc-panel">
      <div class="bc-panel__head"><h2 id="confirm-title" class="bc-panel__title">{{ confirmState.request.title }}</h2></div>
      <div id="confirm-body" class="bc-panel__body rp-dialog__body">
        <p v-for="(line, index) in confirmState.request.lines" :key="index">{{ line }}</p>
        <ul v-if="confirmState.request.items?.length" class="rp-dialog__items">
          <li v-for="item in confirmState.request.items" :key="item">{{ item }}</li>
        </ul>
      </div>
      <div class="bc-panel__foot">
        <button ref="cancelButton" class="bc-button bc-button--secondary" type="button" data-testid="confirm-cancel" @click="answerConfirm(false)">Abbrechen</button>
        <button
          class="bc-button"
          :class="{ 'bc-button--danger': confirmState.request.tone === 'danger' }"
          type="button"
          data-testid="confirm-ok"
          @click="answerConfirm(true)"
        >{{ confirmState.request.confirmLabel }}</button>
      </div>
    </div>
  </dialog>
</template>
