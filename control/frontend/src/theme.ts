export type Theme = 'light' | 'dark'

/** Schlüssel in localStorage, derselbe wie in public/theme-early.js. */
export const THEME_STORAGE_KEY = 'bc-theme'

export function currentTheme(): Theme {
  return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'
}

export function setTheme(theme: Theme): void {
  document.documentElement.setAttribute('data-theme', theme)
  try {
    localStorage.setItem(THEME_STORAGE_KEY, theme)
  } catch {
    // Ohne Speicher gilt die Wahl bis zum Neuladen.
  }
}
