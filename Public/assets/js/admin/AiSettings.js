/**
 * Profil sayfasındaki program asistanı ayarları (servis, API anahtarı, model).
 */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('ai-settings-form');
    if (!form) return;

    const provider = form.querySelector('#ai-provider');
    const key = form.querySelector('#ai-key');
    const model = form.querySelector('#ai-model');
    const loadButton = form.querySelector('#ai-load-models');
    const notify = (title, text, type) => new Toast().prepareToast(title, text, type);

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

    const setModels = (models, placeholder) => {
        model.replaceChildren(...(models.length ? models : [{id: '', label: placeholder}]).map(({id, label}) =>
            new Option(!id || label === id ? label : `${label} (${id})`, id)));
    };

    const isSavedProvider = () => provider.value === form.dataset.savedProvider;

    const updateProvider = () => {
        form.querySelector('#ai-key-url').href = provider.selectedOptions[0].dataset.keyUrl;
        key.placeholder = isSavedProvider() ? key.dataset.savedPlaceholder : '';
    };

    provider.addEventListener('change', () => {
        key.value = '';
        updateProvider();
        const saved = isSavedProvider() ? [{id: form.dataset.savedModel, label: form.dataset.savedModel}] : [];
        setModels(saved, 'Önce modelleri getirin');
    });
    updateProvider();

    loadButton.addEventListener('click', async () => {
        const selected = model.value;
        loadButton.disabled = true;
        const result = await post('/ajax/listaimodels', {provider: provider.value, api_key: key.value.trim()});
        loadButton.disabled = false;
        if (result.status !== 'success') {
            notify('Modeller getirilemedi', result.msg, 'danger');
            return;
        }
        setModels(result.models, '');
        if (result.models.some(({id}) => id === selected)) model.value = selected;
        notify('Anahtar geçerli', 'Listeden bir model seçip kaydedin.', 'success');
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        const result = await post('/ajax/saveaisetting', {
            provider: provider.value,
            api_key: key.value.trim(),
            model: model.value,
            consent: form.querySelector('#ai-consent')?.checked ?? false,
        });
        submit.disabled = false;
        if (result.status === 'success') {
            window.location.reload();
        } else {
            notify('Kaydedilemedi', result.msg, 'danger');
        }
    });

    form.querySelector('#ai-delete')?.addEventListener('click', () => {
        const modal = new Modal();
        modal.prepareModal('API anahtarını sil', 'Kayıtlı API anahtarınız silinecek. Asistanı yeniden kullanmak için anahtarı tekrar girmeniz gerekir.', true, true, 'sm');
        modal.confirmButton.textContent = 'Anahtarı sil';
        modal.confirmButton.classList.replace('btn-success', 'btn-danger');
        modal.confirmButton.addEventListener('click', async () => {
            modal.closeModal();
            const result = await post('/ajax/deleteaisetting');
            if (result.status === 'success') {
                window.location.reload();
            } else {
                notify('Silinemedi', result.msg, 'danger');
            }
        });
        modal.showModal();
    });
});
