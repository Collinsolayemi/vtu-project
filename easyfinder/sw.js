// Bikyensub Service Worker
var CACHE = 'bikyensub-v1';
var PRECACHE = [
  '/',
  '/index.html',
  '/manifest.json'
];

self.addEventListener('install', function(e) {
  e.waitUntil(
    caches.open(CACHE).then(function(c) { return c.addAll(PRECACHE); })
  );
  self.skipWaiting();
});

self.addEventListener('activate', function(e) {
  e.waitUntil(
    caches.keys().then(function(keys) {
      return Promise.all(
        keys.filter(function(k){ return k !== CACHE; }).map(function(k){ return caches.delete(k); })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', function(e) {
  if (e.request.method !== 'GET') return;
  var url = e.request.url;
  if (!url.startsWith(self.location.origin)) return;

  // HTML pages — network first, cache as fallback
  var isPage = /\.(html?|php)(\?.*)?$/.test(url) || /\/$/.test(url);
  if (isPage) {
    e.respondWith(
      fetch(e.request)
        .then(function(r){
          var clone = r.clone();
          caches.open(CACHE).then(function(c){ c.put(e.request, clone); });
          return r;
        })
        .catch(function(){ return caches.match(e.request); })
    );
    return;
  }

  // Static assets — cache first
  e.respondWith(
    caches.match(e.request).then(function(hit){
      if (hit) return hit;
      return fetch(e.request).then(function(r){
        if (!r || r.status !== 200 || r.type === 'opaque') return r;
        var clone = r.clone();
        caches.open(CACHE).then(function(c){ c.put(e.request, clone); });
        return r;
      });
    })
  );
});
