import type { MembershipRole } from '@/types'

/** Bezeichnungen der Rollen bei einem Sender. */
export const ROLE_LABELS: Record<MembershipRole, string> = {
  station_team: 'Sender-Team',
  station_admin: 'Sender-Admin',
  advertiser: 'Werbekunde',
}
