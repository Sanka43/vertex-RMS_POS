import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig, type Plugin } from 'vite'

/**
 * M6 offline POS (docs/m6-spec.md §1): writes dist/sw.js with every built file listed,
 * so the app shell and all lazy route chunks (POS included) are cached on install.
 */
function serviceWorker(): Plugin {
  return {
    name: 'rms-service-worker',
    apply: 'build',
    generateBundle(_, bundle) {
      const files = ['/', '/index.html', '/manifest.webmanifest', '/favicon.svg', ...Object.keys(bundle).map((f) => `/${f}`)]
      const version = Date.now().toString(36)
      const source = `const CACHE = 'rms-shell-${version}'
const FILES = ${JSON.stringify([...new Set(files)])}
self.addEventListener('install', (e) => { e.waitUntil(caches.open(CACHE).then((c) => c.addAll(FILES)).then(() => self.skipWaiting())) })
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k.startsWith('rms-shell-') && k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())) })
self.addEventListener('fetch', (e) => {
  const req = e.request
  const url = new URL(req.url)
  if (req.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/')) return
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match('/index.html', { ignoreVary: true })))
    return
  }
  e.respondWith(caches.match(req, { ignoreVary: true }).then((hit) => hit || fetch(req)))
})
`
      this.emitFile({ type: 'asset', fileName: 'sw.js', source })
    },
  }
}

/** M10b: in dev, /q/<token> opens the public QR entry (qr.html), not the staff app. */
function qrDevEntry(): Plugin {
  return {
    name: 'rms-qr-entry',
    apply: 'serve',
    configureServer(server) {
      server.middlewares.use((req, _res, next) => {
        if (req.url && /^\/q\/[^/?#]+/.test(req.url)) req.url = '/qr.html'
        // M13b: /o/... opens the public online store entry.
        else if (req.url && /^\/o\/[^/?#]+/.test(req.url)) req.url = '/online.html'
        // M13c: /k/ opens the kiosk entry.
        else if (req.url && /^\/k(\/|$|\?)/.test(req.url)) req.url = '/kiosk.html'
        next()
      })
    },
  }
}

export default defineConfig({
  plugins: [react(), tailwindcss(), serviceWorker(), qrDevEntry()],
  server: { host: '127.0.0.1', port: 5173, proxy: { '/api': 'http://127.0.0.1:8000' } },
  // M10b §10: the customer QR page is its own entry (dist/assets/qr-*.js) with no auth/admin/POS code.
  build: { manifest: true, rollupOptions: { input: { main: 'index.html', qr: 'qr.html', online: 'online.html', kiosk: 'kiosk.html' } } },
})
