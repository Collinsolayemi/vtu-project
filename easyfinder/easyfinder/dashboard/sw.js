// EasyFinder Service Worker v3 - never cache dynamic PHP/HTML pages
var CACHE = 'ef-v3';

self.addEventListener('install', function(e) {
  e.waitUntil(caches.open(CACHE).then(function(c) {
    return c.addAll(['./manifest.json']);
  }));
  self.skipWaiting();
});

self.addEventListener('activate', function(e) {
  e.waitUntil(caches.keys().then(function(keys) {
    return Promise.all(keys.filter(function(k){ return k !== CACHE; }).map(function(k){ return caches.delete(k); }));
  }).then(function() {
    return self.clients.claim();
  }));
});

self.addEventListener('fetch', function(e) {
  if (e.request.method !== 'GET') return;
  if (!e.request.url.startsWith(self.location.origin)) return;
  // Only cache static assets; always fetch dynamic PHP/HTML pages from network
  if (!/\.(css|js|png|jpe?g|gif|svg|webp|woff2?|ttf|eot|ico|json)(\?|$)/i.test(e.request.url)) {
    return;
  }
  e.respondWith(
    caches.match(e.request).then(function(hit) {
      if (hit) return hit;
      return fetch(e.request).then(function(r) {
        if (!r || r.status !== 200 || r.type === 'opaque') return r;
        var c = r.clone();
        caches.open(CACHE).then(function(cache){ cache.put(e.request, c); });
        return r;
      });
    })
  );
});
