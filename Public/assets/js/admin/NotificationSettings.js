/**
 * Profil sayfasındaki bildirim tercihleri ve bu cihazda bildirimleri açma/kapatma.
 */
document.addEventListener('DOMContentLoaded', () => {
    // Bildirimlerden gelen bağlantılar (#schedule, #exams, #notes) ilgili sekmeyi açar
    const tab = location.hash && [...document.querySelectorAll("#profileTabs a")].find((link) => link.getAttribute("href") === location.hash);
    if (tab) {
        bootstrap.Tab.getOrCreateInstance(tab).show();
        tab.scrollIntoView();
    }

    // Ayar kartları kapalı gelir; doğrudan bağlantıyla (#notification-settings, #ai-settings) gelindiğinde açılır
    const card = ['#notification-settings', '#ai-settings'].includes(location.hash) && document.querySelector(`${location.hash} .collapsed-card`);
    if (card) {
        card.classList.remove('collapsed-card');
        card.scrollIntoView();
    }

    const form = document.getElementById('notification-settings-form');
    if (!form) return;
    const notify = (title, text, type) => new Toast().prepareToast(title, text, type);

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const preferences = {};
        form.querySelectorAll('[data-type]').forEach((input) => {
            (preferences[input.dataset.type] ??= {})[input.dataset.channel] = input.checked;
        });
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        const result = await PushNotifications.post('/ajax/savenotificationpreferences', {preferences});
        submit.disabled = false;
        notify(result.status === 'success' ? 'Kaydedildi' : 'Kaydedilemedi', result.msg, result.status === 'success' ? 'success' : 'danger');
    });

    const status = form.querySelector('#push-status');
    const toggle = form.querySelector('#push-toggle');

    const unavailableReason = () => {
        if (!window.isSecureContext) return 'açılamıyor; site https ile açılmalı.';
        if (!PushNotifications.isSupported()) {
            // iPad kendini Mac olarak tanıtır
            const isApplePhone = /iPhone|iPad/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
            return isApplePhone
                ? 'açılamıyor; Safari\'de Paylaş > Ana Ekrana Ekle deyip siteyi ana ekrandaki simgeden açın.'
                : 'bu tarayıcıda desteklenmiyor.';
        }
        if (!PushNotifications.bell()?.dataset.publicKey) return 'açılamıyor; sunucuda bildirim anahtarı oluşturulamadı. Sistem yöneticisine bildirin.';
        if (Notification.permission === 'denied') return 'engelli; tarayıcının site ayarlarından bildirimlere izin verin.';
        return null;
    };

    const refresh = async () => {
        const reason = unavailableReason();
        const enabled = !reason && await PushNotifications.isEnabled();
        status.textContent = reason ?? (enabled ? 'açık' : 'kapalı');
        toggle.classList.toggle('d-none', reason !== null);
        toggle.textContent = enabled ? 'Bu cihazda kapat' : 'Bu cihazda aç';
        toggle.dataset.enabled = enabled ? '1' : '';
    };

    toggle.addEventListener('click', async () => {
        toggle.disabled = true;
        try {
            if (toggle.dataset.enabled) {
                await PushNotifications.disable();
            } else if (await Notification.requestPermission() === 'granted') {
                // Tarayıcı ilk abonelikte bildirim servisine kaydolurken yarım dakika kadar bekletebilir
                status.textContent = 'açılıyor, biraz sürebilir…';
                const result = await PushNotifications.subscribe();
                if (result.status !== 'success') {
                    notify('Bildirimler açılamadı', result.msg, 'danger');
                } else {
                    const registration = await navigator.serviceWorker.ready;
                    await registration.showNotification('Bildirimler açıldı', {body: 'Bu cihaza ders ve sınav programı bildirimleri gelecek.', icon: '/assets/images/app_icon_192.png'});
                }
            }
        } catch (error) {
            console.warn(error);
            notify('Bildirimler açılamadı', 'Tarayıcının bildirim servisine ulaşılamadı. Daha sonra tekrar deneyin.', 'danger');
        }
        toggle.disabled = false;
        await refresh();
    });

    refresh();
});
