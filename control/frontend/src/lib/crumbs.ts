import { ref } from 'vue'

export interface Crumb { label: string; to?: string }

/** Pfad in der Kopfzeile, den eine Seite nach dem Laden setzt (etwa mit dem Namen des Senders). */
export const pageCrumbs = ref<Crumb[] | null>(null)
