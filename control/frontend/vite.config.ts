import { fileURLToPath, URL } from 'node:url'
// defineConfig aus vitest/config: kennt zusätzlich den Block `test`, sonst bricht vue-tsc den Bau ab.
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'

// Adresse des Symfony-Servers in der Entwicklung (`symfony serve` oder `php -S`).
const controlUrl = process.env.CONTROL_DEV_URL ?? 'http://127.0.0.1:8180'

export default defineConfig({
  // <radio-player> ist die Web Component aus src/player/; Vue reicht sie an den Browser durch.
  plugins: [vue({ template: { compilerOptions: { isCustomElement: (tag) => tag === 'radio-player' } } })],
  base: '/app/',
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  build: { outDir: '../public/app', emptyOutDir: true },
  server: {
    port: Number(process.env.FRONTEND_DEV_PORT ?? 5180),
    // Host bleibt der der Oberfläche: control nimmt Änderungen nur von der eigenen Herkunft an (Issue 54).
    proxy: Object.fromEntries(['/api', '/status', '/healthz'].map((path) => [path, { target: controlUrl, changeOrigin: false }])),
  },
  // Tests liegen unter tests/, damit vue-tsc -b sie nicht mit den Typen der App prüft.
  test: { environment: 'jsdom', include: ['tests/**/*.spec.ts'], setupFiles: ['tests/setup.ts'], testTimeout: 20_000 },
})
