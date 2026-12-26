import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'

// Drittes Stück neben player.js: das Skript der Seite mit dem Bild eines Senders (/player/video). Es lädt hls.js
// über dasselbe Stück wie der Player, nur in Browsern ohne eigenes HLS. Der Bau von player.js räumt den Ordner vorher leer.
export default defineConfig({
  publicDir: false,
  build: {
    outDir: '../public/player',
    emptyOutDir: false,
    target: 'es2020',
    lib: {
      entry: fileURLToPath(new URL('./src/player/video-page.ts', import.meta.url)),
      name: 'RadioVideoPage',
      formats: ['iife'],
      fileName: () => 'player-video.js',
    },
  },
})
