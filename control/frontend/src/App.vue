<script setup lang="ts">
import { RouterView } from 'vue-router'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import SessionUnavailable from '@/components/SessionUnavailable.vue'
import { session } from '@/session'
</script>

<template>
  <SessionUnavailable v-if="session.error" />
  <RouterView v-else />
  <ConfirmDialog />
</template>
