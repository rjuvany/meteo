/*
 * Estació Meteo service worker.
 *
 * Strategy:
 *  - Pages (navigations): network only; offline → static offline page.
 *    Cached HTML is never shown because it embeds measurements that would
 *    look live.
 *  - Versioned static assets (/assets/*?v=<asset version>): cache first; a
 *    deploy produces new URLs and old entries are trimmed. Unversioned
 *    assets: network first with cache fallback.
 *  - Read-only API (/api/v1/weather/*, except export): network first; on
 *    network failure the last good response is returned with the header
 *    "X-From-Cache: 1" so the UI marks it as not live.
 */
const VERSION = 'v1';
const STATIC_CACHE = `meteo-static-${VERSION}`;
const API_CACHE = `meteo-api-${VERSION}`;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [
    OFFLINE_URL,
    '/assets/css/app.css',
    '/assets/icons/sprite.svg',
    '/assets/icons/favicon.svg',
    '/manifest.webmanifest',
];
const MAX_STATIC_ENTRIES = 80;
const MAX_API_ENTRIES = 40;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keep = new Set([STATIC_CACHE, API_CACHE]);
        const names = await caches.keys();
        await Promise.all(names.filter((n) => n.startsWith('meteo-') && !keep.has(n)).map((n) => caches.delete(n)));
        await self.clients.claim();
    })());
});

async function trim(cacheName, max) {
    const cache = await caches.open(cacheName);
    const keys = await cache.keys();
    for (let i = 0; i < keys.length - max; i++) {
        await cache.delete(keys[i]);
    }
}

async function handleNavigation(request) {
    try {
        return await fetch(request);
    } catch {
        const cache = await caches.open(STATIC_CACHE);
        return (await cache.match(OFFLINE_URL)) || new Response('Sense connexió', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
    }
}

async function handleAsset(request, versioned) {
    const cache = await caches.open(STATIC_CACHE);
    if (!versioned) {
        // Unversioned URLs (sprite, icons, offline styles) may change on deploy: network first.
        try {
            const response = await fetch(request);
            if (response.ok && response.type === 'basic') await cache.put(request, response.clone());
            return response;
        } catch (error) {
            const cached = await cache.match(request);
            if (cached) return cached;
            throw error;
        }
    }
    const cached = await cache.match(request);
    if (cached) return cached;
    const response = await fetch(request);
    if (response.ok && response.type === 'basic') {
        await cache.put(request, response.clone());
        trim(STATIC_CACHE, MAX_STATIC_ENTRIES);
    }
    return response;
}

async function handleApi(request) {
    const cache = await caches.open(API_CACHE);
    try {
        const response = await fetch(request);
        if (response.ok) {
            await cache.put(request, response.clone());
            trim(API_CACHE, MAX_API_ENTRIES);
        }
        return response;
    } catch (error) {
        const cached = await cache.match(request);
        if (!cached) throw error;
        const headers = new Headers(cached.headers);
        headers.set('X-From-Cache', '1');
        return new Response(await cached.blob(), { status: cached.status, statusText: cached.statusText, headers });
    }
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (request.mode === 'navigate') {
        event.respondWith(handleNavigation(request));
        return;
    }
    if (url.pathname.startsWith('/assets/') || url.pathname === '/manifest.webmanifest') {
        event.respondWith(handleAsset(request, url.searchParams.has('v')));
        return;
    }
    if (url.pathname.startsWith('/api/v1/weather/') && url.pathname !== '/api/v1/weather/export') {
        event.respondWith(handleApi(request));
    }
});
