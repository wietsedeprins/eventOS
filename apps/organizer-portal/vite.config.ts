import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

/**
 * The SPA and the API share one origin (here via the Vite proxy, in production via the
 * reverse proxy), so Sanctum's session cookie and CSRF protection work without CORS.
 */
const backend = process.env.EVENTOS_API_URL ?? 'http://127.0.0.1:8000'
const proxy = { target: backend, changeOrigin: false, xfwd: true }

export default defineConfig({
  plugins: [vue(), tailwindcss()],
  server: {
    port: 5173,
    strictPort: true,
    proxy: { '/api': proxy, '/sanctum': proxy, '/storage': proxy },
  },
  preview: {
    port: 4173,
    proxy: { '/api': proxy, '/sanctum': proxy, '/storage': proxy },
  },
  test: { environment: 'happy-dom' },
})
