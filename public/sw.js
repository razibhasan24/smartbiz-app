const CACHE = 'smartbiz-pos-v1';
const SHELL = ['/pos', '/js/pos.js'];
self.addEventListener('install', e => e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting())));
self.addEventListener('activate', e => e.waitUntil(caches.keys().then(k => Promise.all(k.filter(x => x !== CACHE).map(x => caches.delete(x)))).then(() => clients.claim())));
self.addEventListener('fetch', e => {
  const u = new URL(e.request.url);
  if (e.request.method !== 'GET') return;                       // writes always go through the page's offline queue
  if (u.pathname.startsWith('/pos/search')) return;             // page falls back to IndexedDB itself
  e.respondWith(fetch(e.request).then(r => { if (SHELL.includes(u.pathname) || u.host.includes('cdn.jsdelivr.net')) { const c = r.clone(); caches.open(CACHE).then(x => x.put(e.request, c)); } return r; })
    .catch(() => caches.match(e.request)));
});
