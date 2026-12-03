import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// Same-origin in dev: Sanctum cookie auth needs /api and /sanctum on the page's origin.
const api = { target: 'http://localhost:8100', changeOrigin: false }

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: { allowedHosts: ['.trycloudflare.com'], proxy: { '/api': api, '/sanctum': api } },
})
