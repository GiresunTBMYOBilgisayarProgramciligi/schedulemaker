/**
 * Aday ders listesinde, seçili sınav türünde zaten başka bir derse bağlı olan dersler o türün renginde
 * "Bağlı" rozetiyle işaretlenir; kime bağlı olduğu ipucunda (title) gösterilir.
 * Bağlantı bilgisi seçeneklerin data-exam-parents özniteliğinde gelir: {"midterm-exam": "Ders adı", ...}
 */
function setupExamLinkedMarkers() {
    const typeSelect = document.getElementById('combine_exam_type');
    const selects = ['exam_parent_lesson_select', 'exam_child_lesson_select2']
        .map(id => document.getElementById(id))
        .filter(el => el && el.tomselect);
    if (!typeSelect || selects.length === 0) return;

    const parentsOf = (data) => {
        try {
            return JSON.parse(data.examParents || '{}');
        } catch {
            return {};
        }
    };
    const linkTitle = (data) => {
        const parent = parentsOf(data)[typeSelect.value];
        if (!parent) return null;
        const typeLabel = typeSelect.selectedOptions[0]?.textContent.trim() || 'Bu sınav';
        return `${typeLabel} programında ${parent} dersine bağlı`;
    };

    selects.forEach(el => {
        const ts = el.tomselect;
        ts.settings.render.option = (data, escape) => {
            const label = escape(data[ts.settings.labelField] ?? '');
            const title = linkTitle(data);
            if (!title) return `<div>${label}</div>`;
            const badgeClass = typeSelect.selectedOptions[0]?.dataset.badgeClass || 'text-bg-secondary';
            return `<div title="${escape(title)}">${label} `
                + `<span class="badge ${badgeClass} ms-1"><i class="bi bi-link-45deg"></i> Bağlı</span></div>`;
        };
        ts.clearCache();
    });

    // Sınav türü değişince işaretler o türe göre yeniden çizilir
    typeSelect.addEventListener('change', () => {
        selects.forEach(el => {
            el.tomselect.clearCache();
            if (el.tomselect.isOpen) el.tomselect.refreshOptions(false);
        });
    });
}

/** Kaldırılan sınav, eksik salon gibi uyarılar okunabilsin diye pencerede kalır; pencere kapanınca sayfa yenilenir. */
function showCombineResult({msg, warnings}) {
    const modal = document.getElementById('CombineExamLessonModal');
    const line = (className, text) => {
        const element = document.createElement('div');
        element.className = className;
        element.textContent = text;
        return element;
    };
    modal.querySelector('.modal-body').replaceChildren(
        line('alert alert-success', msg),
        ...warnings.map(warning => line('alert alert-warning', warning))
    );
    modal.querySelector('.modal-footer [type="submit"]')?.remove();
    modal.addEventListener('hidden.bs.modal', () => location.reload(), {once: true});
}

document.addEventListener('DOMContentLoaded', function () {
    const combineExamForm = document.getElementById('CombineExamLesson');
    if (!combineExamForm) return;

    // Bütünleme kutusu yalnızca final birleştirirken gösterilir
    const typeSelect = document.getElementById('combine_exam_type');
    const alsoMakeup = document.getElementById('also_makeup');
    const toggleMakeup = () => {
        const isFinal = typeSelect.value === 'final-exam';
        alsoMakeup.disabled = !isFinal;
        document.getElementById('also_makeup_wrapper').classList.toggle('d-none', !isFinal);
    };
    typeSelect.addEventListener('change', toggleMakeup);
    toggleMakeup();

    // Tom-select formEvents.js'teki DOMContentLoaded'da kurulur; kurulumdan sonra çalışsın
    setTimeout(setupExamLinkedMarkers, 0);

    combineExamForm.addEventListener('submit', async function (e) {
        e.preventDefault();

        const formData = new FormData(combineExamForm);
        const parentId = formData.get('parent_lesson_id');
        const childId  = formData.get('child_lesson_id');
        const examType = formData.get('exam_type');

        // İki accordion'dan hangisinin dolu olduğunu belirle
        const hasParent = parentId && parentId !== '0';
        const hasChild  = childId && childId !== '0';

        if (!examType) {
            new Toast().prepareToast('Uyarı', 'Lütfen sınav türünü seçin.', 'warning');
            return;
        }

        if (!hasParent && !hasChild) {
            new Toast().prepareToast('Uyarı', 'Lütfen bir ders seçin.', 'warning');
            return;
        }

        // Hangi yönde bağlama yapılıyor?
        let currentLessonId = document.querySelector('#CombineExamLesson input[name="lesson_id"]');
        if (!currentLessonId) {
             currentLessonId = window.location.pathname.split('/').pop();
        } else {
             currentLessonId = currentLessonId.value;
        }

        const finalParentId = hasParent ? parentId : currentLessonId;
        const finalChildId  = hasChild  ? childId  : currentLessonId;

        try {
            const res = await fetch('/ajax/combineExamLesson', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({
                    parent_lesson_id: parseInt(finalParentId),
                    child_lesson_id: parseInt(finalChildId),
                    exam_type: examType,
                    also_makeup: formData.has('also_makeup'),
                    // Sayfada gösterilen dönem (formdaki gizli alanlar); sunucu işlemi bu döneme göre yapar
                    semester: formData.get('semester'),
                    academic_year: formData.get('academic_year')
                })
            });
            const data = await res.json();

            if (data.status === 'success') {
                if (data.warnings?.length) {
                    showCombineResult(data);
                    return;
                }
                new Toast().prepareToast('Başarılı', data.msg, 'success');
                if (data.redirect === 'self') setTimeout(() => location.reload(), 1200);
            } else {
                new Toast().prepareToast('Hata', data.msg || 'Bir hata oluştu.', 'danger');
            }
        } catch (err) {
            new Toast().prepareToast('Hata', 'Bağlantı hatası.', 'danger');
        }
    });
});
