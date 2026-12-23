const cachePrefix = 'siakad-offline-';
const cacheName = cachePrefix + 'v1';
const offlinePage = '/offline.html';

self.addEventListener('install', event => {
    event.waitUntil((async () => {
        const response = await fetch(offlinePage, {
            cache: 'reload',
            credentials: 'omit',
            redirect: 'error',
        });

        if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) {
            throw new Error('Halaman offline tidak tersedia');
        }

        const cache = await caches.open(cacheName);
        await cache.put(offlinePage, response);
    })());
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys
            .filter(key => key.startsWith(cachePrefix) && key !== cacheName)
            .map(key => caches.delete(key)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', event => {
    const { request } = event;
    if (request.method !== 'GET' || request.mode !== 'navigate'
        || new URL(request.url).origin !== self.location.origin) {
        return;
    }

    event.respondWith(fetch(request).catch(async () => {
        const cache = await caches.open(cacheName);
        return await cache.match(offlinePage) || Response.error();
    }));
});
