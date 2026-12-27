/**
 * Telefon/tarayıcı bildirimlerini gösteren service worker. Sayfaları önbelleğe almaz.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data?.json() ?? {};
    } catch {
        // Bozuk içerikte de bildirim gösterilmelidir; tarayıcı sessiz push'a izin vermez
    }

    event.waitUntil((async () => {
        await self.registration.showNotification(data.title || 'Yeni bildirim', {
            body: data.body || '',
            icon: '/assets/images/app_icon_192.png',
            tag: data.tag || undefined,
            // Öğrenci bildiriminde yenisi eskisinin yerine geçer ama yine ses çıkarır
            renotify: Boolean(data.tag && data.renotify),
            data: {url: data.url || '/admin/notifications'},
        });
        const windows = await self.clients.matchAll({type: 'window'});
        windows.forEach((client) => client.postMessage('notification'));
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data?.url || '/admin/notifications', self.location.origin);
    if (url.origin === self.location.origin) {
        event.waitUntil(self.clients.openWindow(url.href));
    }
});
