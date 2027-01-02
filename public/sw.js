// Shows messages on the phone. A push carries no words: they are asked for here, with the sign-in of this browser.
const hex = (b) => [...new Uint8Array(b)].map((x) => x.toString(16).padStart(2, '0')).join('');

async function words() {
    try {
        const s = await self.registration.pushManager.getSubscription();
        const d = hex(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(s.endpoint)));
        const r = await fetch(`/api/phone/message?d=${d}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
        if (r.ok) return await r.json();
    } catch { /* No connection or signed out: the short text below is enough. */ }
    return { title: 'Something is new', body: 'Open the app to see it.', link: '/' };
}

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
self.addEventListener('push', (e) => e.waitUntil(words().then((m) => self.registration.showNotification(m.title, { body: m.body ?? '', icon: '/icon-192.png', tag: m.link, renotify: true, data: m.link }))));
self.addEventListener('notificationclick', (e) => {
    e.notification.close();
    const link = typeof e.notification.data === 'string' && /^\/(?!\/)/.test(e.notification.data) ? e.notification.data : '/';
    e.waitUntil(self.clients.matchAll({ type: 'window' }).then((open) => {
        const one = open.find((c) => new URL(c.url).pathname.startsWith('/admin') === false);
        return one ? one.navigate(link).then((c) => c && c.focus()) : self.clients.openWindow(link);
    }));
});
