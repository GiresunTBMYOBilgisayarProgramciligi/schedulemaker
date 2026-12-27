/**
 * Giriş yapmamış öğrencinin, program kartındaki düğmeyle bir sınıfın bildirimlerini açıp kapatması.
 * getSchedule.js kartı yükledikten sonra çalışır; abonelik işlemleri notifications.js içindedir.
 */
document.addEventListener('scheduleLoaded', () => {
    // Bu tarayıcının takip ettiği sınıflar ve bunların sunucuya hangi abonelik adresiyle kaydedildiği
    const FOLLOWS_KEY = 'push_follows';
    const ENDPOINT_KEY = 'push_follows_endpoint';

    const saved = () => JSON.parse(localStorage.getItem(FOLLOWS_KEY) ?? '[]');
    const same = (a, b) => a.program_id === b.program_id && a.class_no === b.class_no;
    const save = (follows) => localStorage.setItem(FOLLOWS_KEY, JSON.stringify(follows));
    const notify = (title, text, type) => new Toast().prepareToast(title, text, type);

    const send = async (follows, publicKey) => {
        const sub = await PushNotifications.browserSubscription(publicKey);
        for (const {program_id, class_no} of follows) {
            const result = await PushNotifications.post('/ajax/followprogram', {subscription: sub.toJSON(), program_id, class_no});
            if (result.status !== 'success') return result;
        }
        localStorage.setItem(ENDPOINT_KEY, sub.endpoint);
        return {status: 'success'};
    };

    /** Kullanılmayan aboneliği tarayıcıdan da siler; aynı tarayıcıda oturum açan kullanıcının aboneliğine dokunmaz */
    const dropUnused = async () => {
        if (saved().length === 0 && !PushNotifications.isActive()) await (await PushNotifications.subscription())?.unsubscribe();
    };

    document.querySelectorAll('.program-follow').forEach(async (button) => {
        const {publicKey, academicYear} = button.dataset;
        const follow = {program_id: Number(button.dataset.programId), class_no: Number(button.dataset.classNo), year: academicYear};
        const isOn = () => saved().some((item) => same(item, follow) && item.year === academicYear);

        const render = () => {
            const on = isOn() && PushNotifications.unavailableReason(publicKey) === null && Notification.permission === 'granted';
            button.setAttribute('aria-pressed', String(on));
            button.classList.toggle('btn-warning', on);
            button.classList.toggle('btn-outline-warning', !on);
            button.classList.toggle('text-body', !on);
            button.querySelector('i').className = on ? 'bi bi-bell-fill' : 'bi bi-bell';
            button.querySelector('span').textContent = on ? 'Bildirim açık' : 'Bildirim al';
        };

        const turnOn = async () => {
            const reason = PushNotifications.unavailableReason(publicKey);
            if (reason) return notify('Bildirimler', `Bildirimler ${reason}`, 'warning');
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') return notify('Bildirimler açılmadı', 'Bildirim almak için tarayıcının sorduğu izni vermelisiniz.', 'warning');
            // Tarayıcı ilk abonelikte bildirim servisine kaydolurken yarım dakika kadar bekletebilir
            button.querySelector('span').textContent = 'Açılıyor…';
            const others = saved().filter((item) => !same(item, follow) && item.year === academicYear);
            const sub = await PushNotifications.subscription();
            const isNewDevice = sub?.endpoint !== localStorage.getItem(ENDPOINT_KEY);
            const result = await send(isNewDevice ? [...others, follow] : [follow], publicKey);
            if (result.status !== 'success') {
                await dropUnused();
                return notify('Bildirimler açılamadı', result.msg, 'danger');
            }
            save([...others, follow]);
            const registration = await navigator.serviceWorker.ready;
            await registration.showNotification('Bildirimler açıldı', {
                body: `${follow.class_no}. sınıfın ders ve sınav programı yayınlanınca veya değişince haber vereceğiz.`,
                icon: '/assets/images/app_icon_192.png',
                data: {url: '/'},
            });
        };

        const turnOff = async () => {
            const endpoint = localStorage.getItem(ENDPOINT_KEY);
            if (endpoint) {
                const result = await PushNotifications.post('/ajax/unfollowprogram', {endpoint, program_id: follow.program_id, class_no: follow.class_no});
                if (result.status !== 'success') return notify('Bildirimler kapatılamadı', result.msg, 'danger');
            }
            save(saved().filter((item) => !same(item, follow)));
            await dropUnused();
        };

        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                await (button.getAttribute('aria-pressed') === 'true' ? turnOff() : turnOn());
            } catch (error) {
                console.warn(error);
                notify('Bildirim ayarı değiştirilemedi', 'Tarayıcının bildirim servisine ulaşılamadı. Daha sonra tekrar deneyin.', 'danger');
            }
            button.disabled = false;
            render();
        });

        render();
        // Tarayıcı aboneliği yenilediyse takipler yeni adresle yeniden kaydedilir
        if (button.getAttribute('aria-pressed') === 'true') {
            try {
                const sub = await PushNotifications.subscription();
                if (sub?.endpoint !== localStorage.getItem(ENDPOINT_KEY)) {
                    await send(saved().filter((item) => item.year === academicYear), publicKey);
                }
            } catch (error) {
                console.warn('Bildirim takibi yenilenemedi', error);
            }
        }
    });
});
