<script setup lang="ts">
import type { Connection } from '@/types'

defineProps<{ connection: Connection }>()
</script>

<template>
  <div class="rp-stack">
    <h3 style="margin: 0">Anleitungen</h3>
    <details class="rp-guide">
      <summary>LibreTime</summary>
      <ol>
        <li>In LibreTime unter <strong>Einstellungen → Streams</strong> einen Ausgang hinzufügen oder einen bestehenden bearbeiten.</li>
        <li v-if="connection.protocol === 'icecast'">Diensttyp <strong>Icecast</strong>, Server <code>{{ connection.host }}</code>, Port <code>{{ connection.port }}</code>, Mount <code>{{ connection.mount }}</code>, Benutzer <code>{{ connection.user }}</code>.</li>
        <li v-else>Diensttyp <strong>Shoutcast</strong>, Server <code>{{ connection.host }}</code>, Port <code>{{ connection.shoutcast_port }}</code>.</li>
        <li>Das Passwort von oben eintragen, Format und Bitrate wie unter „Format der Zuspielung“ wählen.</li>
        <li>Speichern. Die Verbindung steht, sobald LibreTime sendet; die Übersicht zeigt das an.</li>
      </ol>
    </details>
    <details class="rp-guide">
      <summary>RadioBOSS</summary>
      <ol>
        <li>In RadioBOSS <strong>Einstellungen → Broadcasting</strong> öffnen und einen Eintrag hinzufügen.</li>
        <li v-if="connection.protocol === 'icecast'">Servertyp <strong>Icecast</strong>, Adresse <code>{{ connection.host }}</code>, Port <code>{{ connection.port }}</code>, Mount <code>{{ connection.mount }}</code>, Benutzer <code>{{ connection.user }}</code>.</li>
        <li v-else>Servertyp <strong>Shoutcast (v1)</strong>, Adresse <code>{{ connection.host }}</code>, Port <code>{{ connection.shoutcast_port }}</code>.</li>
        <li>Passwort von oben, dazu Format und Bitrate wie unter „Format der Zuspielung“.</li>
        <li>Unter <strong>Titel</strong> „Titel senden“ aktivieren, damit die Plattform die Titelliste füllt.</li>
      </ol>
    </details>
  </div>
</template>
