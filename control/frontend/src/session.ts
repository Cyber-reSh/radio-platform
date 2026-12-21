import { reactive } from 'vue'
import { api, ApiError, setTimeouts } from './api'
import type { Me, Meta } from './types'

export const session = reactive<{ user: Me | null; meta: Meta | null; loaded: boolean }>({ user: null, meta: null, loaded: false })

export async function loadSession(force = false): Promise<void> {
  if (session.loaded && !force) return
  const [meta, user] = await Promise.all([
    api<Meta>('GET', '/api/meta', undefined, { allowUnauthorized: true }).catch(() => null),
    api<Me>('GET', '/api/me', undefined, { allowUnauthorized: true }).catch((error: unknown) => {
      if (error instanceof ApiError && error.status === 401) return null
      throw error
    }),
  ])
  session.meta = meta
  setTimeouts(meta?.request_timeout_seconds, meta?.upload_timeout_seconds)
  session.user = user
  session.loaded = true
}

export function setUser(user: Me | null): void {
  session.user = user
  session.loaded = true
}

/** Hat die Person nur Zugang als Werbekunde, also keinen Betrieb und keine andere Rolle? */
export function isAdvertiserOnly(): boolean {
  const user = session.user
  if (!user || user.is_operator || user.memberships.length === 0) return false

  return user.memberships.every((m) => m.role === 'advertiser')
}

/** Darf die angemeldete Person diesen Sender verwalten? */
export function canManage(slug: string): boolean {
  const user = session.user
  if (!user) return false

  return user.is_operator || user.memberships.some((m) => m.station === slug && m.role === 'station_admin')
}
