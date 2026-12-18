/**
 * Einstieg der Player-Datei (/player.js). Registriert <radio-player> und setzt bei
 * <script src=".../player.js" data-player="<id>"> den Player hinter das Skript oder in data-target.
 */
import { RadioPlayer } from './element'

if (!customElements.get('radio-player')) customElements.define('radio-player', RadioPlayer)

const script = document.currentScript as HTMLScriptElement | null
if (script?.src) RadioPlayer.base = new URL(script.src, location.href).origin
const id = script?.dataset.player
if (script && id) {
  const player = document.createElement('radio-player')
  player.dataset.player = id
  if (script.dataset.form) player.dataset.form = script.dataset.form
  const target = script.dataset.target ? document.querySelector(script.dataset.target) : null
  if (target) target.append(player)
  else script.insertAdjacentElement('afterend', player)
}
