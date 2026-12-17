import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { setUnauthorizedHandler } from './api'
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
  { path: '/password/forgot', component: () => import('./views/ForgotPasswordView.vue'), meta: { public: true, title: 'Passwort vergessen' } },
  { path: '/password/reset/:token', component: () => import('./views/ResetPasswordView.vue'), meta: { public: true, title: 'Neues Passwort' } },
  { path: '/invite/:token', component: () => import('./views/InvitationView.vue'), meta: { public: true, title: 'Einladung annehmen' } },
  { path: '/shared/:token', component: () => import('./views/SharedReportView.vue'), meta: { public: true, title: 'Mediadaten' } },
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
      { path: 'templates', component: () => import('./views/TemplatesView.vue'), meta: { title: 'Stream-Vorlagen', operator: true } },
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
  if (to.meta.public) return true
  if (!session.user) return { path: '/login', query: to.fullPath !== '/' ? { from: to.fullPath } : {} }
  if (to.meta.operator && !session.user.is_operator) return { path: '/' }
  // Werbekunden sehen nur Mediadaten; Übersicht und Senderseiten führen sie dorthin.
  if (isAdvertiserOnly() && !to.path.startsWith('/reports')) return { path: '/reports' }

  return true
})

router.afterEach((to) => {
  const name = session.meta?.platform_name ?? 'Radio-Plattform'
  document.title = to.meta.title ? `${to.meta.title} – ${name}` : name
})

setUnauthorizedHandler(() => {
  session.user = null
  const current = router.currentRoute.value
  if (!current.meta.public) void router.push({ path: '/login', query: { from: current.fullPath } })
})
