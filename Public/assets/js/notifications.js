/**
 * Bildirimler: menü çubuğundaki zil ve bu tarayıcının telefon/tarayıcı bildirim aboneliği (Web Push).
 * Yönetim panelinde ve (çıkışta aboneliği kapatmak için) ana sayfada yüklenir.
 */
const PushNotifications = (() => {
    // Aboneliği açan kullanıcı ve sunucuya kaydedilen adres; ortak bilgisayarda başkasının bildirimleri görünmesin
    const USER_KEY = 'push_user';
    const ENDPOINT_KEY = 'push_endpoint';

    const bell = () => document.getElementById('notification-bell');
    const isSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    const post = async (url, data = {}) => {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify(data),
            });
            return await response.json();
        } catch {
            return {status: 'error', msg: 'Sunucuya ulaşılamadı. Tekrar deneyin.'};
        }
    };

    const keyBytes = (base64Url) => {
        const base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), (c) => c.charCodeAt(0));
    };

    const subscription = async () => {
        if (!isSupported()) return null;
        const registration = await navigator.serviceWorker.getRegistration('/');
        return registration ? registration.pushManager.getSubscription() : null;
    };

    /** Yalnızca bu kullanıcının açtığı abonelik */
    const isEnabled = async () => localStorage.getItem(USER_KEY) === bell()?.dataset.userId && (await subscription()) !== null;

    const usesKey = (sub, key) => {
        const current = sub.options?.applicationServerKey;
        if (!current) return true;
        const bytes = new Uint8Array(current);
        return bytes.length === key.length && bytes.every((byte, i) => byte === key[i]);
    };

    /** Bildirimlerin bu cihazda neden açılamadığı; açılabiliyorsa null */
    const unavailableReason = (publicKey) => {
        if (!window.isSecureContext) return 'açılamıyor; site https ile açılmalı.';
        if (!isSupported()) {
            // iPad kendini Mac olarak tanıtır
            const isApplePhone = /iPhone|iPad/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
            return isApplePhone
                ? 'açılamıyor; Safari\'de Paylaş > Ana Ekrana Ekle deyip siteyi ana ekrandaki simgeden açın.'
                : 'bu tarayıcıda desteklenmiyor.';
        }
        if (!publicKey) return 'açılamıyor; sunucuda bildirim anahtarı oluşturulamadı. Sistem yöneticisine bildirin.';
        if (Notification.permission === 'denied') return 'engelli; tarayıcının site ayarlarından bildirimlere izin verin.';
        return null;
    };

    /** Tarayıcının bu anahtarla aboneliği; yoksa veya anahtar değiştiyse oluşturur. Bildirim izni önceden alınmış olmalıdır. */
    const browserSubscription = async (publicKey) => {
        const key = keyBytes(publicKey);
        await navigator.serviceWorker.register('/sw.js');
        const registration = await navigator.serviceWorker.ready;
        let sub = await registration.pushManager.getSubscription();
        if (sub && !usesKey(sub, key)) {
            await sub.unsubscribe();
            sub = null;
        }
        return sub ?? registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: key});
    };

    /**
     * Aboneliği (yoksa oluşturup) sunucuya kaydeder. Bildirim izni önceden alınmış olmalıdır.
     */
    const subscribe = async () => {
        const sub = await browserSubscription(bell().dataset.publicKey);
        const result = await post('/ajax/savepushsubscription', sub.toJSON());
        if (result.status === 'success') {
            localStorage.setItem(USER_KEY, bell().dataset.userId);
            localStorage.setItem(ENDPOINT_KEY, sub.endpoint);
        } else {
            await sub.unsubscribe();
        }
        return result;
    };

    const disable = async () => {
        const sub = await subscription();
        localStorage.removeItem(USER_KEY);
        localStorage.removeItem(ENDPOINT_KEY);
        if (!sub) return {status: 'success'};
        const result = await post('/ajax/deletepushsubscription', {endpoint: sub.endpoint});
        await sub.unsubscribe();
        return result;
    };

    /**
     * Tarayıcı aboneliği yenilediyse veya sunucunun anahtarı değiştiyse yeniden kaydeder; aboneliği başka bir kullanıcı açtıysa kapatır.
     */
    const sync = async () => {
        const owner = localStorage.getItem(USER_KEY);
        if (!isSupported() || !owner || !bell()) return;
        const sub = await subscription();
        if (owner !== bell().dataset.userId) {
            await sub?.unsubscribe();
            localStorage.removeItem(USER_KEY);
            localStorage.removeItem(ENDPOINT_KEY);
            return;
        }
        const key = bell().dataset.publicKey;
        if (Notification.permission !== 'granted' || !key) return;
        if (!sub || sub.endpoint !== localStorage.getItem(ENDPOINT_KEY) || !usesKey(sub, keyBytes(key))) {
            await subscribe();
        }
    };

    return {post, bell, subscription, browserSubscription, unavailableReason, isEnabled, subscribe, disable, sync, isActive: () => localStorage.getItem(USER_KEY) !== null};
})();

document.addEventListener('DOMContentLoaded', () => {
    PushNotifications.sync().catch((error) => console.warn('Bildirim aboneliği eşitlenemedi', error));

    // Çıkış yapılan tarayıcıya bildirim gelmeye devam etmesin
    document.querySelectorAll('a[href="/auth/logout"]').forEach((link) => link.addEventListener('click', async (event) => {
        if (!PushNotifications.isActive()) return;
        event.preventDefault();
        const timeout = new Promise((resolve) => setTimeout(resolve, 3000));
        await Promise.race([PushNotifications.disable().catch(() => null), timeout]);
        window.location.href = link.href;
    }));

    const bell = PushNotifications.bell();
    if (!bell) return;
    const count = bell.querySelector('#notification-count');
    const list = bell.querySelector('#notification-list');

    const message = (text) => {
        const element = document.createElement('div');
        element.className = 'px-3 py-3 text-body-secondary';
        element.textContent = text;
        return element;
    };

    const item = ({id, title, body, read, created_at}) => {
        const link = document.createElement('a');
        link.href = `/admin/opennotification/${id}`;
        link.className = 'dropdown-item text-wrap py-2';
        [[title, read ? '' : 'fw-bold'], [body, 'small text-body-secondary'], [created_at, 'small text-body-tertiary']].forEach(([text, className]) => {
            const line = document.createElement('div');
            line.className = className;
            line.textContent = text;
            link.append(line);
        });
        return link;
    };

    const setCount = (unread) => {
        count.textContent = unread;
        count.classList.toggle('d-none', unread === 0);
    };

    const show = ({unread, notifications}) => {
        setCount(unread);
        list.replaceChildren(...(notifications.length ? notifications.map(item) : [message('Henüz bildiriminiz yok.')]));
    };

    const load = async () => {
        const result = await PushNotifications.post('/ajax/getnotifications');
        if (result.status !== 'success') {
            list.replaceChildren(message('Bildirimler yüklenemedi.'));
            return;
        }
        show(result);
    };

    bell.addEventListener('show.bs.dropdown', load);
    // Site açıkken gelen bildirim zile de yansır
    navigator.serviceWorker?.addEventListener('message', (event) => {
        if (event.data === 'notification') load();
    });

    // Telefon/tarayıcı bildirimi kapalı olsa da yeni bildirimler sayfa yenilenmeden görünür
    const POLL_MS = 30_000;
    // Başında kimse olmayan açık sekme oturumu süresiz canlı tutmasın
    const IDLE_MS = 60 * 60_000;
    const MAX_FAILURES = 3;
    let lastActivity = Date.now();
    let lastPoll = Date.now();
    let failures = 0;

    const poll = async () => {
        if (document.hidden || failures >= MAX_FAILURES || Date.now() - lastActivity > IDLE_MS) return;
        lastPoll = Date.now();
        const result = await PushNotifications.post('/ajax/getnotifications');
        if (result.status !== 'success') {
            failures++;
            return;
        }
        failures = 0;
        if (String(result.unread) === count.textContent) return;
        show(result);
    };
    // Sekmeye veya bilgisayarın başına dönülünce beklemeden bakılır
    const wake = () => {
        lastActivity = Date.now();
        if (document.hidden || Date.now() - lastPoll < POLL_MS) return;
        failures = 0;
        poll();
    };
    setInterval(poll, POLL_MS);
    document.addEventListener('visibilitychange', wake);
    ['pointerdown', 'pointermove', 'keydown'].forEach((type) => document.addEventListener(type, wake, {passive: true}));

    document.querySelectorAll('[data-notifications-read]').forEach((button) => button.addEventListener('click', async () => {
        const result = await PushNotifications.post('/ajax/marknotificationsread');
        if (result.status !== 'success') return;
        await load();
        document.querySelectorAll('[data-notification-new]').forEach((badge) => badge.remove());
        document.querySelectorAll('[data-notification-title]').forEach((title) => title.classList.remove('fw-bold'));
    }));
});
