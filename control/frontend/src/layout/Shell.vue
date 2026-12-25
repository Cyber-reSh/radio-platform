<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import { AudioLines, Bell, FileChartColumn, LayoutDashboard, Menu, Moon, Radio, ScrollText, SlidersHorizontal, Sun, Users, Server } from '@lucide/vue'
import logo from '@/assets/bc/logo/bc-logo-light-noclaim.svg'
import { api } from '@/api'
import { isAdvertiserOnly, session, setUser } from '@/session'
import { currentTheme, setTheme, type Theme } from '@/theme'
import { pageCrumbs } from '@/lib/crumbs'
import { useOverview } from '@/lib/overview'

const route = useRoute()
const router = useRouter()
const theme = ref<Theme>(currentTheme())
const railOpen = ref(false)
const burger = ref<HTMLButtonElement | null>(null)
const firstItem = ref<HTMLElement | null>(null)
const overview = useOverview()
const disturbed = computed(() => overview.data?.totals.disturbed ?? 0)
const bellLabel = computed(() => {
  if (!overview.data) return 'Leitstand: Stand wird geladen'
  if (disturbed.value === 0) return 'Leitstand: keine Störung'

  return `Leitstand: ${disturbed.value} Sender mit Störung`
})

const navigation = computed(() => {
  const reports = { to: '/reports', label: 'Mediadaten', icon: FileChartColumn, match: (p: string) => p.startsWith('/reports') }
  const items = isAdvertiserOnly()
    ? [reports]
    : [
        { to: '/', label: 'Übersicht', icon: LayoutDashboard, match: (p: string) => p === '/' },
        { to: '/stations', label: 'Sender', icon: Radio, match: (p: string) => p.startsWith('/stations') },
        reports,
      ]
  const operator = session.user?.is_operator
    ? [
        { to: '/templates', label: 'Stream-Formate', icon: AudioLines, match: (p: string) => p.startsWith('/templates') },
        { to: '/edges', label: 'Edge-Server', icon: Server, match: (p: string) => p.startsWith('/edges') },
        { to: '/accounts', label: 'Konten', icon: Users, match: (p: string) => p.startsWith('/accounts') },
        { to: '/settings', label: 'Einstellungen', icon: SlidersHorizontal, match: (p: string) => p.startsWith('/settings') },
        { to: '/audit', label: 'Protokoll', icon: ScrollText, match: (p: string) => p.startsWith('/audit') },
      ]
    : []

  return { items, operator }
})

const crumbs = computed(() => pageCrumbs.value ?? route.meta.crumbs ?? [{ label: String(route.meta.title ?? '') }])
const initial = computed(() => (session.user?.name ?? '?').trim().charAt(0).toUpperCase())

function chooseTheme(next: Theme): void {
  theme.value = next
  setTheme(next)
}

async function toggleRail(open: boolean): Promise<void> {
  railOpen.value = open
  await nextTick()
  if (open) firstItem.value?.focus()
  else burger.value?.focus()
}

function onKey(event: KeyboardEvent): void {
  if (event.key === 'Escape' && railOpen.value) void toggleRail(false)
}

async function logout(): Promise<void> {
  try {
    await api('POST', '/api/logout', undefined, { allowUnauthorized: true })
  } finally {
    setUser(null)
    await router.push('/login')
  }
}

watch(() => route.fullPath, () => {
  if (railOpen.value) railOpen.value = false
})
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

function setFirstItem(element: unknown, index: number): void {
  if (index === 0) firstItem.value = element as HTMLElement | null
}
</script>

<template>
  <a class="rp-skip" href="#content">Zum Inhalt springen</a>
  <div class="bc-brandbar" aria-hidden="true" data-testid="brandbar"></div>
  <div class="bc-app" :data-rail="railOpen ? 'open' : 'closed'">
    <nav class="bc-rail" id="rail" aria-label="Module">
      <div class="bc-rail__brand">
        <img :src="logo" alt="bright color" width="170" height="28" />
        <span class="rp-wordmark" data-testid="wordmark">{{ session.meta?.platform_name ?? 'Radio-Plattform' }}</span>
      </div>
      <ul class="bc-rail__nav">
        <li v-for="(item, index) in navigation.items" :key="item.to">
          <RouterLink
            :ref="(el) => setFirstItem((el as { $el?: HTMLElement } | null)?.$el ?? null, index)"
            class="bc-rail__item"
            :to="item.to"
            :aria-current="item.match(route.path) ? 'page' : undefined"
          >
            <component :is="item.icon" class="bc-rail__icon" aria-hidden="true" />{{ item.label }}
          </RouterLink>
        </li>
        <template v-if="navigation.operator.length">
          <li class="bc-rail__heading">Betrieb</li>
          <li v-for="item in navigation.operator" :key="item.to">
            <RouterLink class="bc-rail__item" :to="item.to" :aria-current="item.match(route.path) ? 'page' : undefined">
              <component :is="item.icon" class="bc-rail__icon" aria-hidden="true" />{{ item.label }}
            </RouterLink>
          </li>
        </template>
      </ul>
      <div class="bc-rail__foot">
        <p class="bc-only-narrow rp-rail-user"><RouterLink to="/account">Mein Konto</RouterLink> · <button class="bc-logout" type="button" @click="logout">Abmelden</button></p>
        Version {{ session.meta?.version ?? '–' }}
      </div>
    </nav>
    <div class="bc-shade" :hidden="!railOpen" @click="toggleRail(false)"></div>

    <div class="bc-main">
      <header class="bc-topbar">
        <button ref="burger" class="bc-burger" type="button" aria-controls="rail" :aria-expanded="railOpen" @click="toggleRail(!railOpen)">
          <Menu class="bc-icon" aria-hidden="true" /><span class="bc-sr">Menü</span>
        </button>
        <nav class="bc-crumbs" aria-label="Pfad">
          <template v-for="(crumb, index) in crumbs" :key="index">
            <span v-if="index > 0" aria-hidden="true">/</span>
            <RouterLink v-if="crumb.to && index < crumbs.length - 1" :to="crumb.to">{{ crumb.label }}</RouterLink>
            <span v-else :aria-current="index === crumbs.length - 1 ? 'page' : undefined">{{ crumb.label }}</span>
          </template>
        </nav>
        <span class="bc-topbar__spacer"></span>
        <RouterLink class="bc-iconbtn" to="/" :title="bellLabel" data-testid="bell">
          <Bell class="bc-icon" aria-hidden="true" />
          <span v-if="disturbed > 0" class="bc-count" aria-hidden="true" data-testid="bell-count">{{ disturbed }}</span>
          <span class="bc-sr">{{ bellLabel }}</span>
        </RouterLink>
        <div class="bc-mode" role="group" aria-label="Darstellung">
          <button type="button" data-mode="light" :aria-pressed="theme === 'light'" @click="chooseTheme('light')">
            <Sun aria-hidden="true" /><span class="bc-sr">Hell</span>
          </button>
          <button type="button" data-mode="dark" :aria-pressed="theme === 'dark'" @click="chooseTheme('dark')">
            <Moon aria-hidden="true" /><span class="bc-sr">Dunkel</span>
          </button>
        </div>
        <div class="bc-user">
          <RouterLink class="bc-avatar" to="/account" title="Mein Konto" aria-hidden="true" tabindex="-1">{{ initial }}</RouterLink>
          <span class="bc-user__text">
            <RouterLink class="bc-user__name" to="/account" title="Mein Konto" data-testid="account-link">{{ session.user?.name }}</RouterLink>
            <button class="bc-logout" type="button" @click="logout">Abmelden</button>
          </span>
        </div>
      </header>

      <main class="bc-content" id="content" tabindex="-1">
        <RouterView />
      </main>
    </div>
  </div>
</template>
