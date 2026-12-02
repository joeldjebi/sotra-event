/*
 * ACCES TRANS — service worker de la plateforme web spectateur (PWA).
 *
 * - Pages du site : réseau d'abord, copie gardée en cache ; sans réseau, la dernière copie, sinon /hors-ligne.
 *   Les Pass déjà ouverts (et ceux listés dans « Mes Pass ») restent donc affichables, QR compris, sans réseau.
 * - Fichiers statiques (/build, /pwa) : cache d'abord.
 * - Jamais de cache pour l'espace professionnel, l'API, Livewire, le paiement ni les requêtes autres que GET.
 * - Message « clear-pages » : efface les pages gardées (déconnexion).
 * - App convoyeur web (/pro) : sa page est gardée à part (réseau d'abord), pour s'ouvrir sans réseau ; ses données
 *   (missions, manifeste, scans en attente) sont dans le stockage du navigateur, jamais dans ce cache.
 */
const VERSION = 'v2';
const PAGES = `acces-trans-pages-${VERSION}`;
const ASSETS = `acces-trans-assets-${VERSION}`;
const PRO = `acces-trans-pro-${VERSION}`;
const OFFLINE_URL = '/hors-ligne';
const SITE_PAGES = [/^\/$/, /^\/evenements\//, /^\/mes-pass/, /^\/mon-trajet/, /^\/mon-compte/, /^\/mes-reclamations/, /^\/pass\//, /^\/hors-ligne$/];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(PAGES).then((cache) => cache.add(OFFLINE_URL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('acces-trans-') && ![PAGES, ASSETS, PRO].includes(key)).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

const isSitePage = (url) => SITE_PAGES.some((pattern) => pattern.test(url.pathname));

async function proShell(request) {
    const cache = await caches.open(PRO);

    try {
        const response = await fetch(request);

        if (response.ok && response.type === 'basic') {
            cache.put('/pro', response.clone());
        }

        return response;
    } catch (error) {
        return (await cache.match('/pro')) || Response.error();
    }
}

async function networkFirst(request) {
    const cache = await caches.open(PAGES);

    try {
        const response = await fetch(request);

        if (response.ok && response.type === 'basic') {
            cache.put(request, response.clone());
        }

        return response;
    } catch (error) {
        return (await cache.match(request, { ignoreSearch: false })) || (await cache.match(OFFLINE_URL)) || Response.error();
    }
}

async function cacheFirst(request) {
    const cache = await caches.open(ASSETS);
    const cached = await cache.match(request);

    if (cached) {
        return cached;
    }

    const response = await fetch(request);

    if (response.ok) {
        cache.put(request, response.clone());
    }

    return response;
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/pwa/')) {
        event.respondWith(cacheFirst(request));

        return;
    }

    if (request.mode === 'navigate' && url.pathname === '/pro') {
        event.respondWith(proShell(request));

        return;
    }

    if (request.mode === 'navigate' && isSitePage(url)) {
        event.respondWith(networkFirst(request));
    }
});

self.addEventListener('message', (event) => {
    const data = event.data || {};

    if (data.type === 'clear-pages') {
        event.waitUntil(caches.delete(PAGES).then(() => caches.open(PAGES)).then((cache) => cache.add(OFFLINE_URL)));
    }

    // « Mes Pass » demande de garder chaque Pass pour l'usage hors ligne.
    if (data.type === 'keep-pages' && Array.isArray(data.urls)) {
        event.waitUntil(caches.open(PAGES).then((cache) => Promise.all(
            data.urls
                .map((href) => new URL(href, self.location.origin))
                .filter((url) => url.origin === self.location.origin && isSitePage(url))
                .map((url) => fetch(url, { credentials: 'same-origin' }).then((response) => response.ok && cache.put(url.href, response)).catch(() => null)),
        )));
    }
});
