const quickCollectionPage = new URL(self.registration.scope);

self.addEventListener('install', function (event) {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', function (event) {
    const url = new URL(event.request.url);
    if (url.origin === quickCollectionPage.origin && url.pathname === quickCollectionPage.pathname) {
        event.respondWith(fetch(event.request, {cache: 'no-store'}));
    }
});
