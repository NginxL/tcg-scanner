/*
 * Service worker of the installable app (PWA).
 *
 * It keeps the app shell and static files only:
 * - Precached on install: the offline page, its stylesheet and the icons.
 * - /build/ (scripts and styles): a file name with a content hash never changes, so it is served cache first; a file
 *   without a hash (development build) is fetched network first, with the kept copy as fallback.
 * - Pages: network only. They carry the signed-in person's data and a CSRF token, so no page is ever stored; when the
 *   server cannot be reached a navigation gets /offline.html.
 * - Never touched (the browser handles them as if there were no worker): everything that is not a GET, /api/ (match,
 *   confirm, collection), the login and logout, camera frames (they only travel in POST bodies to /api/match) and
 *   other origins.
 *
 * Plain JavaScript on purpose: a worker must be served from the root of its scope, and public/ is served as is. A new
 * deploy is picked up because the browser compares this file byte by byte on every start (Caddy sends it with
 * "Cache-Control: no-cache"); the new worker takes over at once (skipWaiting, clients.claim) and deletes the caches of
 * older versions. Raise VERSION when a precached file (offline page, icons) changes.
 */

const VERSION = 'v1';
const CACHE = `shell-${VERSION}`;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [OFFLINE_URL, '/offline.css', '/icon-192.png', '/favicon.svg'];
const HASHED_FILE = /\.[0-9a-f]{8,}\.[a-z0-9]+$/;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

/** The only paths whose responses are ever stored. */
function isStatic(url) {
    return url.pathname.startsWith('/build/') || PRECACHE.includes(url.pathname);
}

async function cacheFirst(request) {
    const cached = await caches.match(request);
    if (cached) {
        return cached;
    }

    return store(request, await fetch(request));
}

async function networkFirst(request) {
    try {
        return await store(request, await fetch(request));
    } catch (error) {
        const cached = await caches.match(request);
        if (cached) {
            return cached;
        }
        throw error;
    }
}

async function store(request, response) {
    if (response.ok) {
        const cache = await caches.open(CACHE);
        await cache.put(request, response.clone());
    }

    return response;
}

async function pageOrOffline(request) {
    try {
        return await fetch(request);
    } catch (error) {
        const offline = await caches.match(OFFLINE_URL);
        if (offline) {
            return offline;
        }
        throw error;
    }
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/')) {
        return;
    }

    if (isStatic(url) && !request.headers.has('range')) {
        event.respondWith(HASHED_FILE.test(url.pathname) || PRECACHE.includes(url.pathname) ? cacheFirst(request) : networkFirst(request));

        return;
    }

    if (request.mode === 'navigate' && url.pathname !== '/login' && url.pathname !== '/logout') {
        event.respondWith(pageOrOffline(request));
    }
});
