import { api } from '@/api'
import { listenersSentence, reconnectSentence } from '@/lib/confirm'
import type { LiveResponse } from '@/types'

export interface StationListeners {
  /** Alle Hörer des Senders; null, solange keine Live-Daten vorliegen. */
  total: number | null
  /** Hörer je Stream (Kürzel der Vorlage). */
  streams: Record<string, number>
}

/** Frischer Stand der Hörer für eine Rückfrage. Fehlt er, nennt die Rückfrage das und bleibt bedienbar. */
export async function stationListeners(slug: string): Promise<StationListeners> {
  try {
    const live = await api<LiveResponse>('GET', `/api/stations/${slug}/live`)

    return {
      total: live.live?.listeners_total ?? null,
      streams: Object.fromEntries(live.streams.map((s) => [s.template, s.listeners])),
    }
  } catch {
    return { total: null, streams: {} }
  }
}

/** Absätze für Änderungen, nach denen der Encoder eines Senders neu startet. */
export function restartLines(stationName: string, listeners: number | null): string[] {
  const reconnect = reconnectSentence(listeners)

  return [`Der Encoder von ${stationName} startet dafür neu.`, reconnect ? `${listenersSentence(listeners)} ${reconnect}` : listenersSentence(listeners)]
}
