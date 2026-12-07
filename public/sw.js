// Workspace als App: macht die Seite installierbar und zeigt ohne Netz eine eigene Seite.
// Bewusst wird nichts zwischengespeichert: Mails, Termine und Notizen bleiben nur auf dem Server.
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()))

const OFFLINE = `<!doctype html><html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex">
<title>Keine Verbindung</title><style>
:root{color-scheme:light dark}
html,body{margin:0;height:100%;background:#f4f3f1;color:#1f1e1c;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
@media (prefers-color-scheme:dark){html,body{background:#121211;color:#ecebe8}p{color:#a29e96!important}button{background:#292927!important;color:#ecebe8!important;border-color:#34342f!important}}
main{height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;padding:24px;text-align:center}
svg{width:40px;height:40px;stroke:currentColor;fill:none;stroke-width:1.6;stroke-linecap:round;stroke-linejoin:round;opacity:.6;margin-bottom:6px}
h1{font-size:18px;margin:0}p{margin:0;color:#77736c}
button{margin-top:14px;height:36px;padding:0 16px;border-radius:10px;border:1px solid #e6e3de;background:#fff;color:inherit;font:inherit;font-weight:500;cursor:pointer}
</style></head><body><main>
<svg viewBox="0 0 24 24"><path d="M2 8.8a15 15 0 0 1 20 0M5 12.6a10 10 0 0 1 14 0M8.5 16.4a5 5 0 0 1 7 0"/><path d="M12 20h.01"/><path d="M3 3l18 18"/></svg>
<h1>Keine Verbindung</h1><p>Sobald du wieder online bist, geht es hier weiter.</p>
<button onclick="location.reload()">Erneut versuchen</button>
</main><script>addEventListener('online',()=>location.reload())</script></body></html>`

self.addEventListener('fetch', (e) => {
  if (e.request.mode !== 'navigate') return
  e.respondWith(fetch(e.request).catch(() => new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })))
})
