/*
 * The staff app's service worker. It keeps no data: every request goes to the server as before. Only when a whole
 * page cannot be loaded (no connection) does it show the offline page, instead of the browser's error, with a button
 * to try again. The panel's own navigation (Inertia) and every form, file and API call are not touched.
 */
const CACHE = 'staff-offline-v1';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.add(new Request(OFFLINE, { cache: 'reload' }))));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate' || event.request.method !== 'GET') return;
    event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE)));
});
