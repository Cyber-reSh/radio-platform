import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'

// Eigene Datei für fremde Seiten: <script src="https://<kürzel>.<OUT_DOMAIN>/player.js" data-player="…">.
// Ohne Abhängigkeiten, als IIFE, damit sie auf jeder Seite ohne Module läuft.
export default defineConfig({
  // Dateien aus frontend/public gehören zur Oberfläche, nicht neben player.js (#45).
  publicDir: false,
  build: {
    outDir: '../public/player',
    emptyOutDir: true,
    target: 'es2020',
    lib: {
      entry: fileURLToPath(new URL('./src/player/index.ts', import.meta.url)),
      name: 'RadioPlayer',
      formats: ['iife'],
      fileName: () => 'player.js',
    },
  },
})
