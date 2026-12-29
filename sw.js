// Service Worker der Teamkabine: zeigt Erinnerungen (Push-Mitteilungen) an.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => {
  let d = {}; try { d = e.data ? e.data.json() : {}; } catch (x) {}
  e.waitUntil(self.registration.showNotification(d.title || 'Teamkabine', {
    body: d.body || 'Bitte für morgen zu- oder absagen.', icon: 'bilder/apple-touch-icon.png', badge: 'bilder/favicon.png',
    tag: d.tag || 'teamkabine', data: { url: new URL(d.url || './', self.registration.scope).href }
  }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data || {}).url || self.registration.scope;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(cs => {
    for (const c of cs) if (c.url.startsWith(self.registration.scope) && 'focus' in c) return c.focus();
    return self.clients.openWindow(url);
  }));
});
