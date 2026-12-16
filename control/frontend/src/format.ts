const dateTime = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })

export function formatDateTime(value: string | null | undefined): string {
  return value ? dateTime.format(new Date(value)) : '–'
}

export function codecLabel(codec: string, profile: string | null): string {
  if (codec === 'mp3') return 'MP3'
  return { lc: 'AAC-LC', he: 'HE-AAC', he_v2: 'HE-AAC v2' }[profile ?? 'lc'] ?? 'AAC'
}
