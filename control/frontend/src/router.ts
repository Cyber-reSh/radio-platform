import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { setSecondFactorHandler, setUnauthorizedHandler } from './api'
import { isAdvertiserOnly, loadSession, session } from './session'
import Shell from './layout/Shell.vue'
import { pageCrumbs } from './lib/crumbs'
import { legacyStationTabPath, LEGACY_STATION_TABS } from './lib/stationTabs'

declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    public?: boolean
    operator?: boolean
    crumbs?: { label: string; to?: string }[]
  }
}

export const routes: RouteRecordRaw[] = [
  { path: '/setup', component: () => import('./views/SetupView.vue'), meta: { public: true, title: 'Ersteinrichtung' } },
  { path: '/login', component: () => import('./views/LoginView.vue'), meta: { public: true, title: 'Anmelden' } },
  { path: '/login/link', component: () => import('./views/LoginLinkView.vue'), meta: { public: true, title: 'Anmelden' } },
  { path: '/password/forgot', component: () => import('./views/ForgotPasswordView.vue'), meta: { public: true, title: 'Passwort vergessen' } },
  // Das Token dieser Links steht im Fragment (#…), das der Browser nie an einen Server schickt. Links aus älteren
  // Mails tragen es im Pfad und werden auf die neue Form umgeleitet.
  { path: '/password/reset', component: () => import('./views/ResetPasswordView.vue'), meta: { public: true, title: 'Neues Passwort' } },
  { path: '/password/reset/:token', redirect: (to) => ({ path: '/password/reset', hash: `#${String(to.params.token)}` }), meta: { public: true } },
  { path: '/invite', component: () => import('./views/InvitationView.vue'), meta: { public: true, title: 'Einladung annehmen' } },
  { path: '/invite/:token', redirect: (to) => ({ path: '/invite', hash: `#${String(to.params.token)}` }), meta: { public: true } },
  { path: '/report-mail', component: () => import('./views/ReportMailView.vue'), meta: { public: true, title: 'Mediadaten per Mail' } },
  { path: '/shared', component: () => import('./views/SharedReportView.vue'), meta: { public: true, title: 'Mediadaten' } },
  { path: '/shared/:token', redirect: (to) => ({ path: '/shared', hash: `#${String(to.params.token)}` }), meta: { public: true } },
  {
    path: '/',
    component: Shell,
    children: [
      { path: '', component: () => import('./views/HomeView.vue'), meta: { title: 'Übersicht' } },
      { path: 'stations', component: () => import('./views/StationsView.vue'), meta: { title: 'Sender' } },
      {
        path: `stations/:slug/:tab(${Object.keys(LEGACY_STATION_TABS).join('|')})`,
        redirect: (to) => legacyStationTabPath(String(to.params.slug), String(to.params.tab)) ?? '/stations',
      },
      { path: 'stations/:slug/:tab?', component: () => import('./views/StationView.vue'), meta: { title: 'Sender' } },
      { path: 'reports', component: () => import('./views/AdvertiserView.vue'), meta: { title: 'Mediadaten' } },
      { path: 'reports/:slug/:period(\\d{4}-\\d{2})', component: () => import('./views/ReportView.vue'), meta: { title: 'Mediadaten' } },
      { path: 'account', component: () => import('./views/AccountView.vue'), meta: { title: 'Mein Konto' } },
      { path: 'templates', component: () => import('./views/TemplatesView.vue'), meta: { title: 'Stream-Formate', operator: true } },
      { path: 'edges', component: () => import('./views/EdgesView.vue'), meta: { title: 'Edge-Server', operator: true } },
      { path: 'accounts', component: () => import('./views/AccountsView.vue'), meta: { title: 'Konten', operator: true } },
      { path: 'settings', component: () => import('./views/SettingsView.vue'), meta: { title: 'Einstellungen', operator: true } },
      { path: 'audit', component: () => import('./views/AuditView.vue'), meta: { title: 'Protokoll', operator: true } },
      { path: ':pathMatch(.*)*', component: () => import('./views/NotFoundView.vue'), meta: { title: 'Nicht gefunden' } },
    ],
  },
]

export const router = createRouter({ history: createWebHistory(), routes })

router.beforeEach(async (to, from) => {
  // Die Seite setzt ihren Pfad selbst; ein Wechsel innerhalb derselben Seite (etwa der Reiter eines Senders) behält ihn.
  if (to.matched.at(-1) !== from.matched.at(-1)) pageCrumbs.value = null
  await loadSession()
  // Ohne Antwort der Plattform gibt es keinen Stand der Anmeldung: App.vue zeigt die Meldung statt einer weißen Seite.
  if (session.error) return to.meta.public ? true : false
  if (to.meta.public) return true
  if (!session.user) return { path: '/login', query: to.fullPath !== '/' ? { from: to.fullPath } : {} }
  // Verlangt die Plattform einen zweiten Faktor, führt bis zur Einrichtung jede Seite zum eigenen Konto.
  if (session.user.second_factor?.setup_required && to.path !== '/account') return { path: '/account' }
  if (to.meta.operator && !session.user.is_operator) return { path: '/' }
  // Werbekunden sehen nur Mediadaten und ihr Konto; Übersicht und Senderseiten führen sie zu den Mediadaten.
  if (isAdvertiserOnly() && !to.path.startsWith('/reports') && to.path !== '/account') return { path: '/reports' }

  return true
})

// Fehlt nach einem Ausrollen ein Teil der Oberfläche (alter Dateiname), lädt die Seite einmal neu und holt den neuen Stand.
router.onError((error, to) => {
  const message = error instanceof Error ? error.message : String(error)
  const missingChunk = /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(message)
  const marker = 'radio-chunk-reload'
  if (missingChunk && sessionStorage.getItem(marker) !== to.fullPath) {
    sessionStorage.setItem(marker, to.fullPath)
    window.location.assign(to.fullPath)
    return
  }
  session.error = missingChunk
    ? 'Ein Teil der Oberfläche ließ sich nicht laden, vermutlich weil die Plattform gerade aktualisiert wurde. Lade die Seite neu.'
    : 'Die Seite ließ sich nicht öffnen. Lade sie neu; bleibt der Fehler, melde dich beim Betreiber.'
})

router.afterEach((to, from) => {
  sessionStorage.removeItem('radio-chunk-reload')
  // Ändert sich nur die Abfrage (Zeitraum, Tag), bleibt der Titel, den die Seite selbst gesetzt hat.
  if (from.matched.length && to.path === from.path) return
  const name = session.meta?.platform_name ?? 'Radio-Plattform'
  document.title = to.meta.title ? `${to.meta.title} – ${name}` : name
})

// Schaltet jemand die Pflicht zum zweiten Faktor ein, während die Oberfläche offen ist, geht es direkt zur Einrichtung.
setSecondFactorHandler(() => {
  void loadSession(true).then(() => router.push('/account'))
})

setUnauthorizedHandler(() => {
  session.user = null
  const current = router.currentRoute.value
  if (!current.meta.public) void router.push({ path: '/login', query: { from: current.fullPath } })
})
