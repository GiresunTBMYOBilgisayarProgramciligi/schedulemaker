/**
 * Giriş yapmamış öğrencinin sınıf bildirimlerini açıp kapatması: ana sayfadaki bildirim şeridinin açtığı pencere (program
 * yayında olmasa da sınıf seçilebilir) ve yayındaki program kartının düğmesi. Abonelik işlemleri notifications.js içindedir.
 */
document.addEventListener('DOMContentLoaded', () => {
    const openButton = document.getElementById('program-follow-open');
    const modal = document.getElementById('programFollowModal');
    // Giriş yapmış kullanıcıya gösterilmez
    if (!openButton || !modal) return;

    // Bu tarayıcının takip ettiği sınıflar ve bunların sunucuya hangi abonelik adresiyle kaydedildiği
    const FOLLOWS_KEY = 'push_follows';
    const ENDPOINT_KEY = 'push_follows_endpoint';
    // ProgramFollowService::MAX_FOLLOWS
    const MAX_FOLLOWS = 10;
    const {publicKey, academicYear: year} = openButton.dataset;

    const saved = () => JSON.parse(localStorage.getItem(FOLLOWS_KEY) ?? '[]').filter((item) => item.year === year);
    const save = (follows) => localStorage.setItem(FOLLOWS_KEY, JSON.stringify(follows));
    const same = (a, b) => a.program_id === b.program_id && a.class_no === b.class_no;
    const isFollowed = (follow) => saved().some((item) => same(item, follow));
    const isAllowed = () => PushNotifications.unavailableReason(publicKey) === null && Notification.permission === 'granted';
    const notify = (title, text, type) => new Toast().prepareToast(title, text, type);

    const send = async (follows) => {
        const sub = await PushNotifications.browserSubscription(publicKey);
        for (const {program_id, class_no} of follows) {
            const result = await PushNotifications.post('/ajax/followprogram', {subscription: sub.toJSON(), program_id, class_no});
            if (result.status !== 'success') return result;
        }
        localStorage.setItem(ENDPOINT_KEY, sub.endpoint);
        return {status: 'success'};
    };

    const isRenewed = async () => (await PushNotifications.subscription())?.endpoint !== localStorage.getItem(ENDPOINT_KEY);

    /** Kullanılmayan aboneliği tarayıcıdan da siler; aynı tarayıcıda oturum açan kullanıcının aboneliğine dokunmaz */
    const dropUnused = async () => {
        if (saved().length === 0 && !PushNotifications.isActive()) await (await PushNotifications.subscription())?.unsubscribe();
    };

    /** @return {Promise<boolean>} Bildirimler açıldıysa true */
    const turnOn = async (follow) => {
        const reason = PushNotifications.unavailableReason(publicKey);
        if (reason) {
            notify('Bildirimler', `Bildirimler ${reason}`, 'warning');
            return false;
        }
        const others = saved().filter((item) => !same(item, follow));
        if (others.length >= MAX_FOLLOWS) {
            notify('Bildirimler açılmadı', `En fazla ${MAX_FOLLOWS} sınıf takip edebilirsiniz. Önce birini kapatın.`, 'warning');
            return false;
        }
        if (await Notification.requestPermission() !== 'granted') {
            notify('Bildirimler açılmadı', 'Bildirim almak için tarayıcının sorduğu izni vermelisiniz.', 'warning');
            return false;
        }
        const result = await send(await isRenewed() ? [...others, follow] : [follow]);
        if (result.status !== 'success') {
            await dropUnused();
            notify('Bildirimler açılamadı', result.msg, 'danger');
            return false;
        }
        save([...others, follow]);
        const registration = await navigator.serviceWorker.ready;
        await registration.showNotification('Bildirimler açıldı', {
            body: `${follow.name} ${follow.class_no}. sınıfın ders ve sınav programı yayınlanınca veya değişince haber vereceğiz.`,
            icon: '/assets/images/app_icon_192.png',
            data: {url: '/'},
        });
        return true;
    };

    const turnOff = async (follow) => {
        const endpoint = localStorage.getItem(ENDPOINT_KEY);
        if (endpoint) {
            const result = await PushNotifications.post('/ajax/unfollowprogram', {endpoint, program_id: follow.program_id, class_no: follow.class_no});
            if (result.status !== 'success') return notify('Bildirimler kapatılamadı', result.msg, 'danger');
        }
        save(saved().filter((item) => !same(item, follow)));
        await dropUnused();
    };

    /** İşlem sürerken düğmeyi kapatır; tarayıcı ilk abonelikte yarım dakika kadar bekletebilir */
    const run = async (button, action) => {
        button.disabled = true;
        try {
            return await action();
        } catch (error) {
            console.warn(error);
            notify('Bildirim ayarı değiştirilemedi', 'Tarayıcının bildirim servisine ulaşılamadı. Daha sonra tekrar deneyin.', 'danger');
        } finally {
            button.disabled = false;
            render();
        }
    };

    // --- Program kartındaki düğme ---

    const cardFollow = ({dataset}) => ({program_id: Number(dataset.programId), class_no: Number(dataset.classNo), name: dataset.programName, year});

    const renderCard = (button) => {
        const on = isAllowed() && isFollowed(cardFollow(button));
        button.setAttribute('aria-pressed', String(on));
        button.classList.toggle('btn-warning', on);
        button.classList.toggle('btn-outline-warning', !on);
        button.classList.toggle('text-body', !on);
        button.querySelector('i').className = on ? 'bi bi-bell-fill' : 'bi bi-bell';
        button.querySelector('span').textContent = on ? 'Bildirim açık' : 'Bildirim al';
    };

    document.addEventListener('scheduleLoaded', () => document.querySelectorAll('.program-follow').forEach((button) => {
        renderCard(button);
        button.addEventListener('click', () => {
            const isOn = button.getAttribute('aria-pressed') === 'true';
            if (!isOn) button.querySelector('span').textContent = 'Açılıyor…';
            run(button, () => (isOn ? turnOff : turnOn)(cardFollow(button)));
        });
    }));

    // --- Pencere ---

    const form = modal.querySelector('form');
    const [unit, department, program, classNo] = ['unit', 'department', 'program', 'class'].map((name) => form.elements[name]);
    const submit = form.querySelector('[type="submit"]');
    const warning = modal.querySelector('#program-follow-warning');
    const list = modal.querySelector('#program-follow-list');

    const fill = (select, placeholder, options) => {
        select.replaceChildren(new Option(placeholder, ''), ...options.map(({id, name}) => new Option(name, id)));
        select.disabled = options.length === 0;
        // Tek seçenek varsa kullanıcı seçmekle uğraşmasın
        if (options.length === 1) select.value = options[0].id;
        select.dispatchEvent(new Event('change'));
    };

    const loadInto = async (select, placeholder, url, key) => {
        const token = select.dataset.request = String(Math.random());
        fill(select, 'Yükleniyor…', []);
        const result = await PushNotifications.post(url);
        // Bu sırada üstteki seçim değiştiyse eski cevap yok sayılır
        if (select.dataset.request !== token) return;
        if (result.status !== 'success') notify('Liste alınamadı', result.msg, 'danger');
        const options = result[key] ?? [];
        select.classOptions = Object.fromEntries(options.map(({id, max_semester}) => [id, max_semester]));
        fill(select, options.length ? placeholder : 'Kayıt bulunamadı', options);
    };

    const clear = (select, placeholder) => {
        select.dataset.request = '';
        fill(select, placeholder, []);
    };

    unit.addEventListener('change', () => unit.value
        ? loadInto(department, 'Bölüm seçiniz', `/ajax/getDepartmentsList/${unit.value}?action=public`, 'departments')
        : clear(department, 'Önce birim seçiniz'));
    department.addEventListener('change', () => department.value
        ? loadInto(program, 'Program seçiniz', `/ajax/getProgramsList/${department.value}?action=public`, 'programs')
        : clear(program, 'Önce bölüm seçiniz'));
    program.addEventListener('change', () => {
        const count = program.value ? Math.min(6, Math.max(1, Math.ceil((program.classOptions?.[program.value] || 4) / 2))) : 0;
        fill(classNo, count ? 'Sınıf seçiniz' : 'Önce program seçiniz', Array.from({length: count}, (_, i) => ({id: i + 1, name: `${i + 1}. Sınıf`})));
    });
    classNo.addEventListener('change', () => { submit.disabled = !classNo.value || PushNotifications.unavailableReason(publicKey) !== null; });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const follow = {program_id: Number(program.value), class_no: Number(classNo.value), name: program.selectedOptions[0].text, year};
        const label = submit.querySelector('span');
        const text = label.textContent;
        label.textContent = 'Açılıyor…';
        run(submit, () => turnOn(follow)).then((done) => {
            label.textContent = text;
            if (done) {
                notify('Bildirimler açıldı', `${follow.name} ${follow.class_no}. sınıf`, 'success');
                classNo.value = '';
                classNo.dispatchEvent(new Event('change'));
            }
        });
    });

    const followName = ({name, class_no}) => `${name ?? 'Program'} ${class_no}. sınıf`;

    const listItem = (follow) => {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex justify-content-between align-items-center gap-2';
        const text = document.createElement('span');
        text.textContent = followName(follow);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-danger';
        button.textContent = 'Kapat';
        button.setAttribute('aria-label', `${text.textContent} bildirimlerini kapat`);
        button.addEventListener('click', () => run(button, () => turnOff(follow)));
        row.append(text, button);
        return row;
    };

    // Hiçbir sınıf takip edilmiyorken sunucunun bastığı yazılar gösterilir
    const [icon, title, text] = ['icon', 'title', 'text'].map((name) => document.getElementById(`program-follow-${name}`));
    const initial = {title: title.textContent, text: text.textContent, button: openButton.textContent};

    const renderStrip = (follows) => {
        const on = follows.length > 0;
        icon.className = on ? 'bi bi-bell-fill' : 'bi bi-bell';
        title.textContent = on ? 'Bildirimler açık' : initial.title;
        text.textContent = on ? follows.map(followName).join(', ') : initial.text;
        openButton.textContent = on ? 'Yönet' : initial.button;
        openButton.classList.toggle('btn-primary', !on);
        openButton.classList.toggle('btn-outline-primary', on);
    };

    const render = () => {
        const reason = PushNotifications.unavailableReason(publicKey);
        const follows = saved();
        warning.textContent = reason ? `Bildirimler ${reason}` : '';
        warning.classList.toggle('d-none', reason === null);
        list.replaceChildren(...follows.map(listItem));
        list.parentElement.classList.toggle('d-none', follows.length === 0);
        renderStrip(isAllowed() ? follows : []);
        document.querySelectorAll('.program-follow').forEach(renderCard);
    };

    modal.addEventListener('show.bs.modal', () => {
        render();
        // Tek birim varsa baştan seçili gelir
        if (unit.value && !department.value) unit.dispatchEvent(new Event('change'));
    });

    render();
    // Tarayıcı aboneliği yenilediyse takipler yeni adresle yeniden kaydedilir
    (async () => {
        if (isAllowed() && saved().length > 0 && await isRenewed()) await send(saved());
    })().catch((error) => console.warn('Bildirim takibi yenilenemedi', error));
});
