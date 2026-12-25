/**
 * Program asistanı sohbet paneli. Sohbet yalnızca bu sayfada tutulur; sayfa yenilenince silinir.
 */
class ScheduleAssistant {
    static MAX_HISTORY = 10;

    constructor(panel) {
        this.panel = panel;
        this.messages = panel.querySelector('#assistant-messages');
        this.intro = panel.querySelector('#assistant-intro');
        this.form = panel.querySelector('#assistant-form');
        this.input = panel.querySelector('#assistant-question');
        this.sendButton = panel.querySelector('#assistant-send');
        this.history = [];
        this.chatId = 0; // "Yeni sohbet"ten sonra gelen eski cevaplar yok sayılır
        this.busy = false;

        this.form.addEventListener('submit', (e) => {
            e.preventDefault();
            this.ask(this.input.value.trim());
        });
        // Enter gönderir, Shift+Enter yeni satır açar
        this.input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                this.form.requestSubmit();
            }
        });
        panel.querySelector('#assistant-clear').addEventListener('click', () => this.clear());
        panel.querySelectorAll('.assistant-example').forEach((button) =>
            button.addEventListener('click', () => this.ask(button.textContent.trim())));
        panel.addEventListener('shown.bs.offcanvas', () => this.input.focus());
    }

    /** Sayfada seçili dönem, program türü ve etkin sekmedeki seçim */
    context() {
        const value = (id) => document.getElementById(id)?.value || '';
        const lecturerTab = document.getElementById('lecturer-tab')?.classList.contains('active');
        const programTab = document.getElementById('program-tab')?.classList.contains('active');
        return {
            academic_year: value('academic_year'),
            semester: value('semester'),
            schedule_type: value('schedule_type') || 'lesson',
            program_id: programTab ? value('program_id') : '',
            lecturer_id: lecturerTab ? value('lecturer_id') : '',
        };
    }

    async ask(question) {
        if (!question || this.busy) return;
        const chatId = this.chatId;
        this.setBusy(true);
        this.intro.classList.add('d-none');
        this.input.value = '';
        this.addMessage(question, 'user');
        const pending = this.addMessage('Programa bakılıyor…', 'pending');

        let result;
        try {
            const response = await fetch('/ajax/askassistant', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify({question, history: this.history, ...this.context()}),
            });
            result = await response.json();
        } catch {
            result = {msg: 'Cevap alınamadı. Bağlantınızı kontrol edip tekrar deneyin.'};
        }

        pending.remove();
        if (chatId !== this.chatId) return;
        this.setBusy(false);
        if (result.status === 'success') {
            const answer = this.addMessage(result.answer, 'assistant');
            if (!result.checked) {
                const note = document.createElement('small');
                note.className = 'd-block mt-2 text-body-secondary';
                note.textContent = 'Bu cevap için programa yeniden bakılmadı.';
                answer.append(note);
            }
            this.history.push({role: 'user', text: question}, {role: 'assistant', text: result.answer});
            this.history = this.history.slice(-ScheduleAssistant.MAX_HISTORY);
        } else {
            const error = this.addMessage(result.msg || 'Cevap alınamadı.', 'error');
            if (result.needs_setup) {
                const link = document.createElement('a');
                link.href = '/admin/profile#ai-settings';
                link.className = 'd-block mt-2';
                link.textContent = 'Asistanı ayarla';
                error.append(link);
            }
            this.input.value = question; // soru kaybolmasın, tekrar gönderilebilsin
        }
        this.input.focus();
    }

    /** Metin her zaman düz metin olarak eklenir; cevaptaki HTML çalışmaz */
    addMessage(text, type) {
        const message = document.createElement('div');
        message.className = `assistant-message assistant-message-${type}`;
        message.textContent = text;
        this.messages.append(message);
        this.messages.scrollTop = this.messages.scrollHeight;
        return message;
    }

    setBusy(busy) {
        this.busy = busy;
        this.sendButton.disabled = busy;
    }

    clear() {
        this.chatId++;
        this.history = [];
        this.messages.querySelectorAll('.assistant-message').forEach((message) => message.remove());
        this.intro.classList.remove('d-none');
        if (this.panel.dataset.ready === '1') this.setBusy(false);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const panel = document.getElementById('assistant-panel');
    if (panel) new ScheduleAssistant(panel);
});
