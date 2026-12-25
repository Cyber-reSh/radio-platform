import { contrastRatio, INK, PAPER } from '@/player/contrast'
import type { PlayerConfig, PlayerOptions } from '@/player/types'
import type { PlayersResponse, PlayerWidget, StationStream } from '@/types'

/** Mindestkontrast für Schrift nach WCAG AA. */
export const MIN_TEXT_CONTRAST = 4.5

export const styleLabels: Record<PlayerOptions['style'], string> = { glass: 'Glas und Cover', console: 'Konsole', station: 'Senderfarbe' }
export const formLabels: Record<PlayerOptions['form'], string> = { capsule: 'Kapsel in der Ecke', bar: 'Leiste über die ganze Breite', card: 'Karte in der Seite', button: 'Knopf, öffnet das Fenster' }
export const cornerLabels: Record<PlayerOptions['corner'], string> = { 'bottom-right': 'Unten rechts', 'bottom-left': 'Unten links', 'bottom-center': 'Unten mittig', 'top-right': 'Oben rechts', 'top-left': 'Oben links' }
export const themeLabels: Record<PlayerOptions['theme'], string> = { auto: 'Wie das Gerät', light: 'Hell', dark: 'Dunkel' }
export const meterLabels: Record<PlayerOptions['meter'], string> = { level: 'Pegel', spectrum: 'Spektrum', off: 'Aus' }

/** Basisadresse für den Einbettungscode: eigene Domain, solange sie bereit ist, sonst die Hörer-Adresse des Senders. */
export function playerBase(embed: PlayersResponse['embed'], options: PlayerOptions): string {
  return options.host && embed.hosts.includes(options.host) ? `https://${options.host}` : embed.base_url
}

/** Hinweise, wenn die gespeicherte Domain oder ein gespeicherter Stream gerade nicht erreichbar ist. */
export function targetWarnings(options: PlayerOptions, embed: PlayersResponse['embed'], running: Pick<StationStream, 'template'>[]): string[] {
  const out: string[] = []
  if (options.host && !embed.hosts.includes(options.host)) {
    out.push(`Die Domain ${options.host} ist entfernt oder gerade nicht bereit. Der Player läuft solange über die Hörer-Adresse ${embed.base_url.replace('https://', '')}. Websites, deren Code die Domain nennt, brauchen den Code von unten.`)
  }
  const missing = [options.stream, options.fallback_stream].filter((slug): slug is string => !!slug && !running.some((s) => s.template === slug))
  if (missing.length) {
    const rest = running.length ? 'Der Player spielt solange einen anderen Stream, der läuft.' : 'Der Player bleibt stumm, denn kein Stream des Senders läuft.'
    out.push(`${missing.length === 1 ? `Der Stream ${missing[0]} ist` : `Die Streams ${missing.join(' und ')} sind`} abgeschaltet. ${rest} Wähle einen anderen oder schalte ihn unter „Hörer-Streams“ ein.`)
  }

  return out
}

export interface EmbedCodes { current: string; pinned: string | null; popup: string }

export function embedCodes(player: PlayerWidget, embed: PlayersResponse['embed']): EmbedCodes {
  const base = playerBase(embed, player.options)
  const id = player.id
  const popupUrl = `${base}/player/${id}`
  const text = escapeHtml(player.options.button_text || 'Live hören')
  return {
    current: `<script src="${base}/player.js" data-player="${id}" async></script>`,
    pinned: embed.integrity
      ? `<script src="${base}/player-${embed.version}.js" integrity="${embed.integrity}" crossorigin="anonymous" data-player="${id}" async></script>`
      : null,
    popup: `<a href="${popupUrl}" target="radio-player-${id}" onclick="window.open(this.href,this.target,'popup,width=400,height=720');return false">${text}</a>`,
  }
}

/** Der Sendeplan als iframe; die Höhe passt die Website selbst an. */
export function scheduleEmbedCode(url: string, stationName: string, theme: PlayerOptions['theme']): string {
  return `<iframe src="${url}?theme=${theme}" title="Sendeplan von ${escapeHtml(stationName)}" style="width:100%;height:600px;border:0" loading="lazy"></iframe>`
}

function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] ?? c)
}

/**
 * Kontrast der Schrift, die der gewählte Hell-/Dunkel-Modus auf eine eigene Fläche setzen würde. Liegt er unter dem
 * Mindestwert, wählt der Player selbst Tinte oder Weiß; der Baukasten sagt das.
 */
export function contrastWarning(options: PlayerOptions): string | null {
  const surface = options.background ?? (options.style === 'station' ? options.accent : null)
  if (!surface) return null
  const text = options.theme === 'light' ? INK : PAPER
  const ratio = contrastRatio(surface, text)
  if (ratio >= MIN_TEXT_CONTRAST) return null
  const fmt = (n: number) => n.toFixed(1).replace('.', ',')
  return `Die Schrift auf dieser Farbe hat nur ${fmt(ratio)}:1 Kontrast, nötig sind ${fmt(MIN_TEXT_CONTRAST)}:1. Der Player wählt dann selbst helle oder dunkle Schrift.`
}

/** Einstellungen für die Vorschau: dieselben Adressen, die die Player-Datei vom Server bekäme. */
export function previewConfig(player: Pick<PlayerWidget, 'id' | 'src'>, options: PlayerOptions, embed: PlayersResponse['embed'], stationName: string, streams: StationStream[]): PlayerConfig {
  const base = playerBase(embed, options)
  return {
    id: player.id,
    version: embed.version,
    base_url: base,
    popup_url: `${base}/player/${player.id}`,
    now_playing_url: `${base}/now-playing.json?player=${player.id}`,
    levels_url: `${base}/now-playing/levels.json`,
    station: { name: stationName, logo_url: null },
    options,
    streams: Object.fromEntries(streams.map((s) => [s.template, { url: `${base}/${s.template}?src=${encodeURIComponent(player.src)}`, type: s.codec === 'aac' ? 'audio/aac' : 'audio/mpeg' }])),
    timing: { poll_seconds: 15, retry_delays: [1, 2, 5], decode_retries: 3, meter_probe_ms: 1500, levels_poll_ms: 500 },
  }
}

/** Nur die geänderten Felder, damit gleichzeitige Änderungen anderer Felder erhalten bleiben. */
export function changedOptions(saved: PlayerOptions, draft: PlayerOptions): Partial<PlayerOptions> {
  const out: Record<string, unknown> = {}
  for (const key of Object.keys(draft) as (keyof PlayerOptions)[]) {
    if (JSON.stringify(saved[key]) !== JSON.stringify(draft[key])) out[key] = draft[key]
  }
  return out as Partial<PlayerOptions>
}
