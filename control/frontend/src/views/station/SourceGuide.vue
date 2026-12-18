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
        <li v-if="connection.protocol === 'icecast'">Diensttyp <strong>Icecast</strong>, Server <code>{{ connection.ingest.host }}</code>, Port <code>{{ connection.ingest.port }}</code>, Mount <code>{{ connection.mount }}</code>, Benutzer <code>{{ connection.user }}</code>. Bei <strong>Verschlüsselung</strong> TLS wählen.</li>
        <li v-else-if="connection.direct">Diensttyp <strong>Shoutcast</strong>, Server <code>{{ connection.direct.host }}</code>, Port <code>{{ connection.direct.shoutcast_port }}</code>.</li>
        <li v-else>Diensttyp <strong>Icecast</strong> wählen: Shoutcast-Ports sind auf dieser Plattform nicht offen.</li>
        <li>Das Passwort von oben eintragen, Format und Bitrate wie unter „Format der Zuspielung“ wählen.</li>
        <li>Speichern. Die Verbindung steht, sobald LibreTime sendet; die Übersicht zeigt das an.</li>
      </ol>
    </details>
    <details class="rp-guide">
      <summary>RadioBOSS</summary>
      <ol>
        <li>In RadioBOSS <strong>Einstellungen → Broadcasting</strong> öffnen und einen Eintrag hinzufügen.</li>
        <li v-if="connection.protocol === 'icecast'">Servertyp <strong>Icecast</strong>, Adresse <code>{{ connection.ingest.host }}</code>, Port <code>{{ connection.ingest.port }}</code>, Mount <code>{{ connection.mount }}</code>, Benutzer <code>{{ connection.user }}</code>, dazu <strong>SSL/TLS</strong> einschalten.</li>
        <li v-else-if="connection.direct">Servertyp <strong>Shoutcast (v1)</strong>, Adresse <code>{{ connection.direct.host }}</code>, Port <code>{{ connection.direct.shoutcast_port }}</code>.</li>
        <li v-else>Servertyp <strong>Icecast</strong> wählen: Shoutcast-Ports sind auf dieser Plattform nicht offen.</li>
        <li>Passwort von oben, dazu Format und Bitrate wie unter „Format der Zuspielung“.</li>
        <li>Unter <strong>Titel</strong> „Titel senden“ aktivieren, damit die Plattform die Titelliste füllt.</li>
      </ol>
    </details>
  </div>
</template>
