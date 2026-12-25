import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'

// Zweites Stück des Players: hls.js für Browser ohne eigenes HLS. Der Player lädt es nur dort, damit player.js für
// alle anderen klein bleibt. Liegt neben player.js; der Bau von player.js räumt den Ordner vorher leer.
export default defineConfig({
  publicDir: false,
  build: {
    outDir: '../public/player',
    emptyOutDir: false,
    target: 'es2020',
    lib: {
      entry: fileURLToPath(new URL('./src/player/hls-library.ts', import.meta.url)),
      name: 'RadioPlayerHlsLibrary',
      formats: ['iife'],
      fileName: () => 'player-hls.js',
    },
  },
})
