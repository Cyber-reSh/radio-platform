import type { State, VideoState } from '@/types'

/** Zustand des Videokanals als Icon mit Wort. */
export function videoStatus(state: Pick<VideoState, 'enabled' | 'connected' | 'available'>): { state: State; label: string } {
  if (!state.available) return { state: 'off', label: 'Nicht eingerichtet' }
  if (!state.enabled) return { state: 'off', label: 'Ausgeschaltet' }

  return state.connected ? { state: 'ok', label: 'Auf Sendung' } : { state: 'warn', label: 'Wartet auf Bild' }
}

/** Zeilen des Feldes „Eigene Qualitäten“ ohne Leerzeilen und Leerzeichen. */
export function ladderLines(text: string): string[] {
  return text.split(/[\n,;]/).map((line) => line.replace(/\s+/g, '')).filter(Boolean)
}

/** „720:3000“ als „720p mit 3000 kbit/s“; unbekannte Einträge bleiben, wie sie sind. */
export function qualityLabel(entry: string): string {
  const match = /^(\d+):(\d+)$/.exec(entry)

  return match ? `${match[1]}p mit ${match[2]} kbit/s` : entry
}

/** Code, mit dem eine fremde Seite das Bild einbettet: 16:9, so breit wie der Platz. */
export function embedCode(pageUrl: string, stationName: string): string {
  const title = `Live-Bild von ${stationName}`.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')

  return `<iframe src="${pageUrl}" title="${title}" style="width:100%;aspect-ratio:16/9;border:0" allow="autoplay; fullscreen" allowfullscreen></iframe>`
}
