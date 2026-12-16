<script setup lang="ts">
import logo from '@/assets/bc/logo/bc-logo-light-noclaim.svg'
import { session } from '@/session'

defineProps<{ greeting?: string }>()
</script>

<template>
  <div class="bc-brandbar" aria-hidden="true"></div>
  <div class="bc-login">
    <section class="bc-login__brand" aria-label="bright color">
      <img :src="logo" alt="bright color" width="220" height="36" />
      <div>
        <h1>{{ greeting ?? 'Moin.' }}</h1>
        <p class="bc-eyebrow" style="color: var(--bc-on-ink-quiet); margin-top: 12px">{{ session.meta?.platform_name ?? 'Radio-Plattform' }}</p>
      </div>
      <p style="margin: 0; color: var(--bc-on-ink-quiet); font-size: 13px">Version {{ session.meta?.version ?? '–' }}</p>
    </section>
    <main class="bc-login__form" id="content">
      <div class="bc-login__card">
        <slot />
      </div>
    </main>
  </div>
</template>
